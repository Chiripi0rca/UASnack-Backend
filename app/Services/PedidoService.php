<?php

namespace App\Services;

use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Events\PedidoListo;
use App\Exceptions\ErrorNegocio;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Services\Notificaciones\Plantillas;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Pedidos del alumno: cada método es un paso de la máquina de estados (§6 del documento general).
//   voySaliendo → #58 (Alfredo). Mete a cocina un pedido "en espera" (§7.3).
// ESQUELETO (Sprint 04). Los completa su tarea y cambia SOLO el contenido:
//   crear → #148 (José Ángel) ✓, con el stock de #192
//   pedidoPorClave y sinRepetirClave → #74 (Ricardo) ✓
//   marcarPagado → #62 (Ricardo) ✓
//   cancelarSinPago → #180 (Ricardo) ✓
// Sprint 05:
//   avisarCambio → #78 (José Ángel) ✓ cada cambio de estado sale por Reverb
//   aceptar, preparar → #111 (José Ángel) ✓
//   marcarListo → #82 (César) ✓
//   rechazar → #114 (José Ángel) ✓
//   cancelarPorUsuario → #94 (Ricardo) ✓
// Sprint 06:
//   PIN con CodigoRetiroService y vence_en al pasar a LISTO → #86 (Ricardo) ✓
//   marcarLlegada → #90 (José Ángel) ✓
//   expirarVencidos → #116 (José Ángel) ✓
//   entregar → #120 (Ricardo) ✓
//   crear revisa el bloqueo por faltas y la ventana sale de la reputación → #126 (Ricardo) ✓
class PedidoService
{
    // Laravel crea estos servicios y los pasa aquí solo (inyección de dependencias).
    //   $capacidad → franjas, cupo de cocina y tiempo de espera
    //   $catalogo  → stock y total calculado en el servidor
    //   $pagos     → el cobro: PedidoService nunca toca la API de Stripe
    //   $avisos    → push o correo al alumno en cada cambio (#83)
    //   $codigos   → PIN y QR de retiro (#86)
    //   $reputacion → faltas por no recoger (#116)
    //   $bitacora  → intentos de PIN fallidos en logs_actividad (#120)
    public function __construct(
        private CapacidadService $capacidad,
        private CatalogoService $catalogo,
        private PagoService $pagos,
        private NotificacionService $avisos,
        private CodigoRetiroService $codigos,
        private ReputacionService $reputacion,
        private BitacoraActividad $bitacora,
    ) {
    }

    // #148: crea el pedido en PENDIENTE_PAGO y su cobro. Los datos de pago van en $pedido->pago.
    // Con una clave repetida regresa el pedido que ya existe (wasRecentlyCreated = false), sin tocar
    // stock ni cupo y sin cobrar otra vez.
    // $franja es la hora de RECOGER; null en modo "voy saliendo", que no reserva cocina.
    public function crear(
        Usuario $usuario,
        int $idTienda,
        array $lineas,
        string $modoRetiro,
        ?Carbon $franja,
        string $claveIdem,
    ): Pedido {
        $pedido = $this->pedidoPorClave($claveIdem, $usuario)
            ?? $this->sinRepetirClave(
                $claveIdem,
                $usuario,
                fn () => $this->crearNuevo($usuario, $idTienda, $lineas, $modoRetiro, $franja, $claveIdem),
            );

        return $pedido->wasRecentlyCreated ? $pedido : $this->conDatosDePago($pedido);
    }

    // Todo lo de un pedido nuevo. Primero se revisa sin cambiar nada (tienda, stock, total, hora);
    // luego, en una transacción: stock → cupo → pedido → cobro. Si algo falla, no queda nada a medias.
    private function crearNuevo(
        Usuario $usuario,
        int $idTienda,
        array $lineas,
        string $modoRetiro,
        ?Carbon $franja,
        string $claveIdem,
    ): Pedido {
        // #126 (HU-32): bloqueado por faltas no puede pedir (403 USUARIO_BLOQUEADO)
        $this->reputacion->validarQuePuedePedir($usuario);

        $tienda = $this->catalogo->tiendaActiva($idTienda); // 404 si no existe o está de baja

        if (! $tienda->cuenta_habilitada) {
            throw new ErrorNegocio('TIENDA_SIN_PAGOS', 'Esta tienda todavía no puede recibir pagos.', 409);
        }

        $this->catalogo->verificarStock($lineas);

        // el total sale del servidor; cualquier precio que mande la app se ignora
        $calculo = $this->catalogo->calcularTotal($lineas, $franja);
        if ((int) $calculo['lineas'][0]['id_tienda'] !== $tienda->id) {
            throw new ErrorNegocio('VARIAS_TIENDAS', 'Un pedido solo puede tener productos de una tienda.', 422);
        }

        $minutos = $this->minutosDeCocina($lineas);
        $pedida = $franja;

        try {
            $franja = $this->validarRetiro($tienda, $modoRetiro, $franja, $minutos);

            return $this->guardarNuevo($usuario, $tienda, $calculo, $modoRetiro, $franja, $minutos, $claveIdem, $lineas);
        } catch (ErrorNegocio $error) {
            // #143 (HU-29, §7.5): la demanda que se perdió por franja llena también cuenta
            if ($error->codigo === 'FRANJA_LLENA' && $pedida) {
                $this->bitacora->registrar(BitacoraActividad::FRANJA_LLENA, $usuario->id, $tienda->id, [
                    'franja' => $pedida->format('Y-m-d H:i'),
                    'minutos' => $minutos,
                ]);
            }
            throw $error;
        }
    }

    // La parte que escribe: stock → cupo → pedido → cobro, todo o nada.
    private function guardarNuevo(Usuario $usuario, Tienda $tienda, array $calculo, string $modoRetiro, ?Carbon $franja, int $minutos, string $claveIdem, array $lineas): Pedido
    {
        return DB::transaction(function () use ($usuario, $tienda, $calculo, $modoRetiro, $franja, $minutos, $claveIdem, $lineas) {
            $this->catalogo->descontarStock($lineas);

            // lo que regresa reservar() (en qué franjas se apartó la cocina) se guarda para poder liberarlo
            $reparto = $franja ? $this->capacidad->reservar($tienda, $franja, $minutos) : [];

            $pedido = Pedido::create([
                'codigo_pedido' => $this->nuevoCodigo(),
                'clave_idempotencia' => $claveIdem,
                'id_usuario' => $usuario->id,
                'id_tienda' => $tienda->id,
                'estado' => EstadoPedido::PendientePago,
                'modo_retiro' => $modoRetiro,
                'total' => $calculo['total'],
                'minutos_cocina' => $minutos,
                'franja_inicio' => $franja?->format('Y-m-d H:i:s'),
                'franja_fin' => $franja?->copy()->addMinutes((int) $tienda->duracion_franja_min)->format('Y-m-d H:i:s'),
                'reparto_cocina' => $reparto,
                'pin_retiro' => $this->codigos->nuevoPin(), // #86: el alumno lo ve hasta que esté LISTO
            ]);

            foreach ($calculo['lineas'] as $linea) {
                $pedido->detalle()->create([
                    'id_producto' => $linea['id_producto'],
                    'cantidad' => $linea['cantidad'],
                    'precio_unitario' => $linea['precio_unitario'],
                    'descuento_aplicado' => $linea['descuento_aplicado'],
                    'subtotal' => $linea['subtotal'],
                    'extras' => $linea['extras'],
                    'quitables' => $linea['quitables'],
                ]);
            }

            // el cobro va al final: si Stripe falla se deshace todo lo de arriba
            $monto = number_format($calculo['total'], 2, '.', '');
            $pedido->setRelation('pago', $this->pagos->crearIntento($usuario, $monto, $tienda, $pedido));

            return $pedido;
        });
    }

    // minutos de cocina del carrito: tiempo_prep_min × cantidad de cada producto
    private function minutosDeCocina(array $lineas): int
    {
        $tiempos = Producto::withoutGlobalScopes()
            ->whereIn('id', array_column($lineas, 'id_producto'))
            ->pluck('tiempo_prep_min', 'id');

        return (int) collect($lineas)->sum(fn (array $l) => $tiempos[$l['id_producto']] * $l['cantidad']);
    }

    // Revisa la hora elegida. Regresa la franja a reservar, o null en "voy saliendo".
    // La hora tiene que ser una de las que la tienda ofrece hoy para este pedido (no vale inventarla).
    private function validarRetiro(Tienda $tienda, string $modoRetiro, ?Carbon $franja, int $minutos): ?Carbon
    {
        if ($modoRetiro === Pedido::RETIRO_VOY_SALIENDO) {
            if (! $this->capacidad->estimarEspera($tienda, $minutos)['voy_saliendo_disponible']) {
                throw new ErrorNegocio('VOY_SALIENDO_NO_DISPONIBLE', 'Ahora no se puede pedir con "voy saliendo". Elige una hora.', 409);
            }

            return null;
        }

        $ofrecidas = $this->capacidad->franjasDisponibles($tienda, now(CapacidadService::ZONA_HORARIA), $minutos, 100);
        $elegida = $franja ? $ofrecidas->first(
            fn (array $f) => $f['fecha'] === $franja->format('Y-m-d') && $f['inicio'] === $franja->format('H:i')
        ) : null;

        if (! $elegida || ! $elegida['disponible']) {
            throw new ErrorNegocio('FRANJA_LLENA', 'Esa hora ya se llenó. Elige otra.', 409);
        }

        return $franja;
    }

    // folio visible (TA-2451). Es único en toda la tabla; si ya se usó, se prueba otro.
    // Pasados 20 intentos usa 6 dígitos, para no quedarse dando vueltas si los de 4 se acaban.
    private function nuevoCodigo(): string
    {
        for ($intento = 0; ; $intento++) {
            $codigo = 'TA-'.($intento < 20 ? random_int(1000, 9999) : random_int(100000, 999999));

            if (! Pedido::withoutGlobalScopes()->where('codigo_pedido', $codigo)->exists()) {
                return $codigo;
            }
        }
    }

    // clave repetida con el pago aún pendiente: la app necesita el client_secret para seguir pagando
    private function conDatosDePago(Pedido $pedido): Pedido
    {
        if ($pedido->estado === EstadoPedido::PendientePago) {
            $pedido->setRelation('pago', $this->pagos->reanudarCobro($pedido));
        }

        return $pedido;
    }

    // #74: el pedido que ya se creó con esta clave, o null si la clave es nueva.
    // Con $usuario, revisa además que el pedido sea suyo: la clave es única en TODA la tabla, así que si
    // otro alumno ya la usó no se le puede regresar su pedido (sería mostrarle datos ajenos) ni crear
    // otro con ella. Se responde 409 y la app genera una clave nueva.
    public function pedidoPorClave(string $claveIdem, ?Usuario $usuario = null): ?Pedido
    {
        // Sin el filtro del encargado (#163): aquí se busca por la clave, venga quien venga
        $pedido = Pedido::withoutGlobalScopes()
            ->where('clave_idempotencia', strtolower($claveIdem))
            ->first();

        if ($pedido && $usuario && $pedido->id_usuario !== $usuario->id) {
            throw new ErrorNegocio(
                'CLAVE_IDEMPOTENCIA_EN_USO',
                'No pudimos registrar tu pedido. Inténtalo de nuevo.',
                409,
            );
        }

        return $pedido;
    }

    // #74: dos peticiones con la misma clave al mismo tiempo (el alumno tocó dos veces o la red reintentó)
    // pueden pasar las dos por pedidoPorClave() antes de que exista el pedido. La restricción UNIQUE de
    // clave_idempotencia deja guardar solo a la primera; la segunda choca aquí y, en vez de responder 500,
    // regresa el pedido que guardó la primera. Así nunca hay dos pedidos ni dos cobros con una clave.
    //
    // crear() (#148) envuelve en esto su transacción:
    //   return $this->sinRepetirClave($claveIdem, $usuario, fn () => DB::transaction(function () { ... }));
    // La transacción va ADENTRO: al chocar ya se deshizo todo (cupo reservado incluido) y se puede volver
    // a consultar. Si choca otra restricción (por ejemplo, un folio repetido), el error se vuelve a lanzar.
    public function sinRepetirClave(string $claveIdem, Usuario $usuario, Closure $crear): Pedido
    {
        try {
            return $crear();
        } catch (UniqueConstraintViolationException $error) {
            return $this->pedidoPorClave($claveIdem, $usuario) ?? throw $error;
        }
    }

    // #62: Stripe confirmó el cobro. Pasa a PAGADO, o a EN_ESPERA en modo "voy saliendo" (§7.3).
    // Nunca se llama desde crear(): el pago solo se da por hecho cuando llega el aviso de Stripe.
    // Solo cambia un pedido que sigue en PENDIENTE_PAGO. Si ya avanzó (otro aviso llegó antes) o se
    // canceló, no lo toca: así un aviso repetido nunca mueve el pedido dos veces.
    public function marcarPagado(Pedido $pedido): Pedido
    {
        return DB::transaction(function () use ($pedido) {
            // Bloqueado hasta terminar: si llegan dos avisos a la vez, el segundo ya lo ve pagado.
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            if ($pedido->estado !== EstadoPedido::PendientePago) {
                return $pedido;
            }

            // "Voy saliendo" se paga y espera, sin entrar a cocina hasta que el alumno avisa (§7.3).
            // Con franja entra directo a la cola de la tienda como pedido nuevo.
            $pedido->estado = $pedido->modo_retiro === Pedido::RETIRO_VOY_SALIENDO
                ? EstadoPedido::EnEspera
                : EstadoPedido::Pagado;
            $pedido->save();
            $this->avisarCambio($pedido);

            return $pedido;
        });
    }

    // #180: cancela un pedido que nunca se pagó y devuelve lo que apartó: su stock y su cocina.
    // Lo llama pedidos:limpiar-pendientes, después de cancelar el cobro en Stripe.
    // Regresa false (sin tocar nada) si el pedido ya no está pendiente: por ejemplo, si el aviso de pago
    // llegó justo antes. Todo en una transacción: o se devuelve todo, o nada.
    public function cancelarSinPago(Pedido $pedido): bool
    {
        return DB::transaction(function () use ($pedido) {
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            if ($pedido->estado !== EstadoPedido::PendientePago) {
                return false;
            }

            $this->devolverLoApartado($pedido);

            $pedido->estado = EstadoPedido::CanceladoSinPago;
            $pedido->cancelado_en = now();
            $pedido->save();

            return true;
        });
    }

    // #58: el alumno pidió en modo "voy saliendo" y su pedido quedó pagado pero EN_ESPERA,
    // sin ocupar cupo de ninguna franja. Al tocar "voy saliendo" el pedido entra a cocina:
    //   - pasa de EN_ESPERA a PAGADO, que es el estado con el que aparece en la columna
    //     "Nuevos" de la cola de la tienda para que lo acepte;
    //   - se calcula en ESE momento cuánto va a tardar, con la cola real de la cocina (§7.3).
    // Si el pedido ya no está EN_ESPERA (por ejemplo, el alumno tocó dos veces), lanza
    // ErrorNegocio('PEDIDO_NO_EN_ESPERA', ..., 409) y no cambia nada.
    // Que el pedido sea del alumno que lo pide lo revisa la ruta (policy), no este método.
    public function voySaliendo(Pedido $pedido): Pedido
    {
        // Todo en una transacción: o se guarda el cambio completo, o no se guarda nada.
        return DB::transaction(function () use ($pedido) {
            // Se vuelve a leer el pedido BLOQUEADO (lockForUpdate) hasta que termine la transacción.
            // Si llegan dos peticiones al mismo tiempo, la segunda espera aquí y, cuando le toca,
            // ya ve el pedido en PAGADO: así nunca entra dos veces a cocina.
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            // Solo un pedido que sigue esperando puede entrar a cocina.
            if ($pedido->estado !== EstadoPedido::EnEspera) {
                throw new ErrorNegocio('PEDIDO_NO_EN_ESPERA', 'Tu pedido ya no está en espera.', 409);
            }

            // Rango de espera con la carga que tiene la cocina ahorita, sumando los minutos
            // de cocina de este pedido. Regresa ['min' => 16, 'max' => 22, ...].
            $espera = $this->capacidad->estimarEspera($pedido->tienda, $pedido->minutos_cocina);

            // Entra a la cola de la tienda como pedido nuevo.
            $pedido->estado = EstadoPedido::Pagado;
            // Se guarda el extremo alto del rango: lo más que debería esperar el alumno.
            // Si la cocina se destraba, el estimado que vea después solo puede bajar.
            $pedido->tiempo_estimado_min = $espera['max'];
            $pedido->save();
            $this->avisarCambio($pedido);

            return $pedido;
        });
    }

    // #111 (HU-21): la tienda acepta un pedido nuevo de su cola. PAGADO → ACEPTADO.
    // Desde aquí el alumno ya no puede cancelarlo sin penalización (HU-16).
    public function aceptar(Pedido $pedido): Pedido
    {
        $pedido = $this->transicion($pedido, [EstadoPedido::Pagado], EstadoPedido::Aceptado, function (Pedido $p) {
            $p->aceptado_en = now();
        });
        $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_ACEPTADO);

        return $pedido;
    }

    // #111 (HU-21): la tienda empieza a prepararlo. ACEPTADO → EN_PREPARACION.
    public function preparar(Pedido $pedido): Pedido
    {
        $pedido = $this->transicion($pedido, [EstadoPedido::Aceptado], EstadoPedido::EnPreparacion);
        $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_EN_PREPARACION);

        return $pedido;
    }

    // #82 (HU-13): el pedido ya está hecho. EN_PREPARACION → LISTO.
    // Sella listo_en: desde ahí corren los minutos que tiene el alumno para recogerlo (§8 E, 15 por omisión).
    // #86: sella también vence_en, el final de esa ventana. Se fija aquí y ya no cambia.
    // PedidoListo dispara el push "Tu pedido está listo" con el folio y la tienda.
    public function marcarListo(Pedido $pedido): Pedido
    {
        return $this->transicion($pedido, [EstadoPedido::EnPreparacion], EstadoPedido::Listo, function (Pedido $p) {
            $p->listo_en = now();
            $p->vence_en = now()->addMinutes($this->minutosParaRecoger($p));
            PedidoListo::dispatch($p);
        });
    }

    // #86: minutos que se guarda el pedido LISTO para este alumno.
    // #126: los de su facultad, reducidos si ya acumuló faltas (§8, capa 2).
    private function minutosParaRecoger(Pedido $pedido): int
    {
        return $this->reputacion->minutosParaRecoger($pedido->usuario);
    }

    // #114 (HU-22): la tienda no puede tomar el pedido. Pide un motivo de la lista cerrada (§6.4).
    // PAGADO, EN_ESPERA o ACEPTADO → RECHAZADO. Ya en preparación no se puede (CA-03): 409.
    // En la misma transacción devuelve el stock y libera la cocina; ya guardado, devuelve el dinero (CA-02).
    public function rechazar(Pedido $pedido, string $motivo): Pedido
    {
        if (! in_array($motivo, Pedido::MOTIVOS_RECHAZO, true)) {
            throw new ErrorNegocio('MOTIVO_INVALIDO', 'Elige un motivo de la lista.', 422);
        }

        $pedido = $this->transicion($pedido, Pedido::ESTADOS_RECHAZABLES, EstadoPedido::Rechazado, function (Pedido $p) use ($motivo) {
            $this->devolverLoApartado($p);
            $p->motivo_rechazo = $motivo;
            $p->cancelado_en = now();
        });

        $this->devolverDinero($pedido);
        $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_RECHAZADO);

        return $pedido;
    }

    // #94 (HU-16): el alumno cancela antes de que la tienda acepte, sin penalización.
    // PAGADO o EN_ESPERA → CANCELADO_POR_USUARIO. Ya aceptado no se puede (409 NO_CANCELABLE).
    // Igual que el rechazo: devuelve stock y cocina en la transacción y luego el 100 % a su tarjeta (HU-10).
    // Que el pedido sea suyo lo revisa el controlador (#95), no este método.
    public function cancelarPorUsuario(Pedido $pedido): Pedido
    {
        try {
            $pedido = $this->transicion($pedido, Pedido::ESTADOS_CANCELABLES, EstadoPedido::CanceladoPorUsuario, function (Pedido $p) {
                $this->devolverLoApartado($p);
                $p->cancelado_en = now();
            });
        } catch (ErrorNegocio $error) {
            if ($error->codigo !== 'ESTADO_NO_PERMITIDO') {
                throw $error;
            }
            throw new ErrorNegocio('NO_CANCELABLE', 'La tienda ya tomó tu pedido; ya no se puede cancelar.', 409);
        }

        $this->devolverDinero($pedido, 'requested_by_customer');
        $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_CANCELADO);

        return $pedido;
    }

    // #90 (HU-15): el alumno avisa "ya llegué" en el mostrador (§6.3).
    // No es un estado: solo sella llego_en (CA-03) y la Cola del panel lo resalta con borde ámbar (CA-02).
    // Solo con el pedido ACEPTADO o EN_PREPARACION (CA-01): antes la tienda ni lo ha tomado, y en LISTO
    // ya se lo están entregando. Fuera de eso: 409 NO_PUEDE_AVISAR_LLEGADA.
    // Tocarlo dos veces no cambia la hora del primer aviso.
    public function marcarLlegada(Pedido $pedido): Pedido
    {
        return DB::transaction(function () use ($pedido) {
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            if (! in_array($pedido->estado, Pedido::ESTADOS_PARA_AVISAR_LLEGADA, true)) {
                throw new ErrorNegocio(
                    'NO_PUEDE_AVISAR_LLEGADA',
                    'Puedes avisar que llegaste cuando la tienda ya aceptó tu pedido.',
                    409,
                );
            }

            if ($pedido->llego_en === null) {
                $pedido->llego_en = now();
                $pedido->save();
                // mismo evento que un cambio de estado: el panel vuelve a pedir la cola y pinta el borde
                $this->avisarCambio($pedido);
            }

            return $pedido;
        });
    }

    // #120 (HU-23): la tienda entrega el pedido al validar el código del alumno. LISTO → ENTREGADO.
    // Las cinco condiciones de §6.2, todas aquí en el servidor:
    //   1. el pedido es de ESTA tienda                → si no, 404 (no se dice que existe en otra)
    //   2. está LISTO                                 → 409 PEDIDO_NO_LISTO
    //   3. dentro de su ventana (vence_en, #86)       → 409 VENTANA_VENCIDA
    //   4. le quedan intentos (intentos_pin < 5)      → 423 PIN_BLOQUEADO (CA-02; solo el admin lo desbloquea)
    //   5. el PIN coincide                            → 422 PIN_INCORRECTO, suma un intento y lo anota en la bitácora
    // $pin = null cuando la tienda escaneó el QR: el token firmado ya probó que es este pedido (#86).
    // Al entregar: sella entregado_en, limpia intentos_pin, cuenta para quitar faltas (#117) y avisa.
    public function entregar(Pedido $pedido, Tienda $tienda, ?string $pin, ?int $idEncargado = null): Pedido
    {
        // El intento fallido se guarda aunque el error se lance: por eso el error sale DESPUÉS de la
        // transacción (lanzarlo adentro desharía el intento sumado).
        [$pedido, $error] = DB::transaction(function () use ($pedido, $tienda, $pin) {
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            if ($pedido->id_tienda !== $tienda->id) {
                throw new ErrorNegocio('PEDIDO_NO_ENCONTRADO', 'No hay un pedido con ese folio en tu tienda.', 404);
            }
            if ($pedido->estado !== EstadoPedido::Listo) {
                throw new ErrorNegocio('PEDIDO_NO_LISTO', $pedido->estado === EstadoPedido::Entregado
                    ? 'Este pedido ya se entregó.'
                    : 'Este pedido todavía no está listo para entregar.', 409);
            }
            if (! $pedido->dentroDeVentana()) {
                throw new ErrorNegocio('VENTANA_VENCIDA', 'Se venció el tiempo para recoger este pedido.', 409);
            }
            if ($pedido->intentos_pin >= Pedido::MAX_INTENTOS_PIN) {
                throw new ErrorNegocio('PIN_BLOQUEADO', 'Este código se bloqueó por demasiados intentos. Pide ayuda al administrador.', 423);
            }

            if ($pin !== null && ! hash_equals($pedido->pin_retiro, $pin)) {
                $pedido->intentos_pin++;
                $pedido->save();

                return [$pedido, 'pin'];
            }

            $pedido->estado = EstadoPedido::Entregado;
            $pedido->entregado_en = now();
            $pedido->intentos_pin = 0;
            $pedido->save();
            $this->avisarCambio($pedido);

            return [$pedido, null];
        });

        if ($error === 'pin') {
            $restantes = Pedido::MAX_INTENTOS_PIN - $pedido->intentos_pin;
            $this->bitacora->registrar(BitacoraActividad::PIN_FALLIDO, $idEncargado, $pedido->id_tienda, [
                'codigo_pedido' => $pedido->codigo_pedido,
                'intentos' => $pedido->intentos_pin,
            ]);

            throw new ErrorNegocio('PIN_INCORRECTO', $restantes > 0
                ? "El PIN no coincide. Quedan {$restantes} ".($restantes === 1 ? 'intento.' : 'intentos.')
                : 'El PIN no coincide. Este código quedó bloqueado.', 422);
        }

        $this->reputacion->caducarFaltas($pedido->usuario);
        $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_ENTREGADO);

        return $pedido;
    }

    // #116 (HU-17): los pedidos LISTO cuya ventana ya venció pasan a NO_RECOGIDO (§8 E).
    // A cada alumno se le registra la falta (#117) y se le avisa. No hay reembolso ni se devuelve el
    // stock: la comida ya se hizo. Lo llama pedidos:expirar cada minuto. Regresa cuántos expiró.
    // Si la tienda lo entregó justo antes, transicion() ve que ya no está LISTO y ese se salta.
    public function expirarVencidos(): int
    {
        $vencidos = Pedido::withoutGlobalScopes()
            ->where('estado', EstadoPedido::Listo)
            ->where('vence_en', '<=', now())
            ->orderBy('id')
            ->get();

        $expirados = 0;
        foreach ($vencidos as $pedido) {
            try {
                $pedido = $this->transicion($pedido, [EstadoPedido::Listo], EstadoPedido::NoRecogido);
            } catch (ErrorNegocio) {
                continue;
            }

            $falta = $this->reputacion->registrarFalta($pedido);
            $this->avisarAlAlumno($pedido, Plantillas::PEDIDO_NO_RECOGIDO, [
                'consecuencia' => Plantillas::textoDeFalta($falta->penalizacion_aplicada),
            ]);
            $expirados++;
        }

        return $expirados;
    }

    // #114: lo que el pedido apartó al crearse regresa: el stock de cada producto y su tiempo de cocina.
    // Va dentro de la transacción de quien lo llama (cancelar o rechazar).
    private function devolverLoApartado(Pedido $pedido): void
    {
        $lineas = $pedido->detalle
            ->map(fn ($linea) => ['id_producto' => $linea->id_producto, 'cantidad' => $linea->cantidad])
            ->all();
        if ($lineas !== []) {
            $this->catalogo->devolverStock($lineas);
        }

        // Lo que apartó reservar() al crearlo (vacío en "voy saliendo")
        if ($pedido->reparto_cocina) {
            $this->capacidad->liberar($pedido->tienda, $pedido->reparto_cocina);
        }
    }

    // #114: reembolso del pedido (#73), ya fuera de la transacción. Si Stripe falla, el pedido ya quedó
    // rechazado o cancelado y pagos:reconciliar vuelve a intentar la devolución cada 15 minutos.
    private function devolverDinero(Pedido $pedido, ?string $motivo = null): void
    {
        try {
            $this->pagos->reembolsar($pedido, $motivo);
        } catch (ErrorNegocio $error) {
            report($error);
        }
    }

    // #111: un paso de la máquina de estados (§6). Bloquea el pedido, revisa que esté en uno de los
    // estados $desde, lo pasa a $hacia ($ademas sella las horas) y avisa por Reverb.
    // Si ya no está en $desde (otra pestaña del panel lo movió, o se canceló) responde 409 y no cambia nada.
    private function transicion(Pedido $pedido, array $desde, EstadoPedido $hacia, ?Closure $ademas = null): Pedido
    {
        return DB::transaction(function () use ($pedido, $desde, $hacia, $ademas) {
            $pedido = Pedido::withoutGlobalScopes()->lockForUpdate()->findOrFail($pedido->id);

            if (! in_array($pedido->estado, $desde, true)) {
                throw new ErrorNegocio(
                    'ESTADO_NO_PERMITIDO',
                    "El pedido está en {$pedido->estado->value} y no puede pasar a {$hacia->value}.",
                    409,
                );
            }

            $pedido->estado = $hacia;
            if ($ademas) {
                $ademas($pedido);
            }
            $pedido->save();
            $this->avisarCambio($pedido);

            return $pedido;
        });
    }

    // #111: push (o correo) al alumno con el folio y la tienda. Sale de la cola: no detiene a la tienda.
    private function avisarAlAlumno(Pedido $pedido, string $plantilla, array $extra = []): void
    {
        $this->avisos->notificar($pedido->usuario, $plantilla, [
            'codigo_pedido' => $pedido->codigo_pedido,
            'tienda' => $pedido->tienda->nombre,
        ] + $extra);
    }

    // #78: avisa por Reverb que el pedido cambió de estado (canal pedido.{codigo}).
    // Se llama dentro de la transacción, pero el evento sale hasta que se guarda (ShouldDispatchAfterCommit).
    private function avisarCambio(Pedido $pedido): void
    {
        PedidoCambioEstado::dispatch($pedido);
    }
}
