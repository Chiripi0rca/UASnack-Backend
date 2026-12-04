<?php

namespace Tests\Concerns;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Enums\EstadoProducto;
use App\Models\Categorias;
use App\Models\Facultades;
use App\Models\OcupacionFranja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Tienda;
use App\Models\Usuario;
use Database\Seeders\JerarquiaInstitucionalSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Datos de prueba de los pedidos del Sprint 05: un alumno, una tienda con su encargado y un producto.
// Lo usan las pruebas de reembolso, seguimiento, cola de la tienda, cancelación y rechazo.
// Quien lo use llama a crearEscenario() en su setUp().
trait PedidosDePrueba
{
    protected Usuario $alumno;

    protected Usuario $encargado;

    protected Tienda $tienda;

    protected Producto $producto;

    protected function crearEscenario(): void
    {
        $this->seed(JerarquiaInstitucionalSeeder::class);
        $idFacultad = Facultades::firstOrFail()->id;

        $this->alumno = $this->crearUsuario('Ana', 'ana@info.uas.edu.mx', Rol::USUARIO, $idFacultad);
        $this->encargado = $this->crearUsuario('Beto', 'beto@info.uas.edu.mx', Rol::ENCARGADO_TIENDA, $idFacultad);

        $this->tienda = Tienda::create([
            'nombre' => 'Cafetería Central',
            'id_facultad' => $idFacultad,
            'id_dueno' => $this->encargado->id,
            'cupo_bajo_demanda' => 3,
            'umbral_espera_min' => 15,
        ]);
        $this->tienda->forceFill(['id_cuenta_stripe' => 'acct_123', 'cuenta_habilitada' => true])->save();

        $this->producto = Producto::create([
            'id_tienda' => $this->tienda->id,
            'id_categoria' => Categorias::firstOrCreate(['nombre' => 'Comida rápida'])->id,
            'nombre' => 'Torta',
            'precio' => 42.50,
            'stock_hoy' => 5,
            'tiempo_prep_min' => 6,
            'tiempo_prep_max' => 8,
            'estado_producto' => EstadoProducto::Disponible->value,
        ]);
    }

    protected function crearUsuario(string $nombre, string $correo, string $rol, ?int $idFacultad = null): Usuario
    {
        $usuario = Usuario::create([
            'nombre' => $nombre,
            'apellido' => 'Prueba',
            'correo_institucional' => $correo,
            'id_facultad' => $idFacultad ?? Facultades::firstOrFail()->id,
            'hash_password' => Hash::make('secreta123'),
            'telefono' => '6671234567',
        ]);
        $usuario->asignarRol($rol);
        $usuario->forceFill(['correo_verificado_en' => now()])->save();

        return $usuario;
    }

    // Pedido de 2 tortas ($85.00, 12 min de cocina a las 11:00) en el estado dado.
    // Con $estadoPago crea también su renglón en pagos (pi_ distinto por pedido).
    protected function crearPedido(
        EstadoPedido $estado,
        ?EstadoPago $estadoPago = EstadoPago::Pagado,
        ?Tienda $tienda = null,
        ?Usuario $alumno = null,
    ): Pedido {
        $tienda ??= $this->tienda;
        $alumno ??= $this->alumno;

        OcupacionFranja::firstOrCreate(
            ['id_tienda' => $tienda->id, 'franja_inicio' => '2026-11-23 11:00:00'],
            ['minutos_ocupados' => 0],
        )->increment('minutos_ocupados', 12);

        $pedido = Pedido::withoutGlobalScopes()->create([
            'codigo_pedido' => 'TA-'.Str::upper(Str::random(6)),
            'clave_idempotencia' => (string) Str::uuid(),
            'id_usuario' => $alumno->id,
            'id_tienda' => $tienda->id,
            'estado' => $estado,
            'modo_retiro' => Pedido::RETIRO_FRANJA,
            'total' => '85.00',
            'minutos_cocina' => 12,
            'franja_inicio' => '2026-11-23 11:00:00',
            'franja_fin' => '2026-11-23 11:10:00',
            'reparto_cocina' => [['franja_inicio' => '2026-11-23 11:00:00', 'minutos' => 12]],
            'pin_retiro' => '0420',
        ]);
        $pedido->detalle()->create([
            'id_producto' => $this->producto->id,
            'cantidad' => 2,
            'precio_unitario' => 42.50,
            'descuento_aplicado' => 0,
            'subtotal' => 85,
        ]);

        if ($estadoPago) {
            Pago::create([
                'id_pedido' => $pedido->id,
                'id_payment_intent' => 'pi_'.$pedido->id,
                'monto' => '85.00',
                'comision_plataforma' => '4.25',
                'estado' => $estadoPago,
            ]);
        }

        return $pedido;
    }
}
