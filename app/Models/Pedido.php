<?php

namespace App\Models;

use App\Enums\EstadoPedido;
use App\Models\Scopes\DeLaTiendaDelEncargado;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Si quien pide es un encargado, solo ve los pedidos de su tienda (#163).
#[ScopedBy([DeLaTiendaDelEncargado::class])]
class Pedido extends Model
{
    const CREATED_AT = 'creado_en';
    const UPDATED_AT = null;

    const RETIRO_FRANJA = 'franja';
    const RETIRO_VOY_SALIENDO = 'voy_saliendo';

    protected $table = 'pedidos';

    // estado, total, pin_retiro y codigo_pedido los pone PedidoService, nunca el cliente:
    // ningún controlador le pasa $request->all() a este modelo (§13.6).
    protected $fillable = [
        'codigo_pedido',
        'clave_idempotencia',
        'id_usuario',
        'id_tienda',
        'estado',
        'modo_retiro',
        'total',
        'metodo_pago',
        'minutos_cocina',
        'franja_inicio',
        'franja_fin',
        // En qué franjas se apartó su cocina, lo que regresa CapacidadService::reservar()
        'reparto_cocina',
        'pin_retiro',
        'tiempo_estimado_min',
        'motivo_rechazo',
        'aceptado_en',
        'listo_en',
        'llego_en',
        'entregado_en',
        'cancelado_en',
        'vence_en',         // #86: hasta cuándo se guarda el pedido LISTO
    ];

    // El alumno solo ve el PIN con el pedido en LISTO, y por su propio endpoint (§6.2).
    protected $hidden = [
        'pin_retiro',
    ];

    protected $casts = [
        'estado' => EstadoPedido::class,
        'total' => 'decimal:2',
        'franja_inicio' => 'datetime',
        'franja_fin' => 'datetime',
        'reparto_cocina' => 'array',
        'creado_en' => 'datetime',
        'aceptado_en' => 'datetime',
        'listo_en' => 'datetime',
        'llego_en' => 'datetime',
        'entregado_en' => 'datetime',
        'cancelado_en' => 'datetime',
        'vence_en' => 'datetime',
    ];

    // Relaciones
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario');
    }

    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class, 'id_tienda');
    }

    public function detalle(): HasMany
    {
        return $this->hasMany(DetallePedido::class, 'id_pedido');
    }

        // Relación: un pedido puede tener varios pagos (un intento fallido y luego uno exitoso, por ejemplo).
    // Uso: $pedido->pagos
    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'id_pedido');
    }

    // #133 (HU-19): la calificación del alumno, si ya calificó (solo una por pedido)
    public function calificacion(): HasOne
    {
        return $this->hasOne(Calificacion::class, 'id_pedido')->withoutGlobalScopes();
    }

    // #79 (HU-16): el alumno puede cancelar sin penalización mientras la tienda no acepta su pedido.
    // Ya pagado (PAGADO, o EN_ESPERA en "voy saliendo"); en ACEPTADO o después, ya no.
    public const ESTADOS_CANCELABLES = [EstadoPedido::Pagado, EstadoPedido::EnEspera];

    public function sePuedeCancelar(): bool
    {
        return in_array($this->estado, self::ESTADOS_CANCELABLES, true);
    }

    // #114 (HU-22): motivos de rechazo, lista cerrada (§6.4). Alimentan reportes de qué se agota y a qué hora.
    public const MOTIVOS_RECHAZO = ['sin_insumos', 'cierre_anticipado', 'no_alcanza_hora'];

    // #114: la tienda puede rechazar mientras no empiece a prepararlo (EN_PREPARACION o después, ya no).
    public const ESTADOS_RECHAZABLES = [EstadoPedido::Pagado, EstadoPedido::EnEspera, EstadoPedido::Aceptado];

    // #90 (HU-15): "ya llegué" solo cuando la tienda ya tomó el pedido y aún no está listo (CA-01).
    public const ESTADOS_PARA_AVISAR_LLEGADA = [EstadoPedido::Aceptado, EstadoPedido::EnPreparacion];

    public function puedeAvisarLlegada(): bool
    {
        return in_array($this->estado, self::ESTADOS_PARA_AVISAR_LLEGADA, true);
    }

    // #120 (HU-23): intentos de PIN por pedido antes de bloquearlo (§13.4)
    public const MAX_INTENTOS_PIN = 5;

    // #86 (HU-14): el pedido LISTO sigue guardado para el alumno (no ha vencido su ventana).
    public function dentroDeVentana(): bool
    {
        return $this->vence_en !== null && now()->lt($this->vence_en);
    }
}
