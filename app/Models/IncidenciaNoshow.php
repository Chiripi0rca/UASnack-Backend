<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// #117 (HU-17): una falta por no recoger un pedido. La escribe ReputacionService, nunca el cliente.
class IncidenciaNoshow extends Model
{
    protected $table = 'incidencias_noshow';

    public $timestamps = false;

    // Las consecuencias posibles, de menor a mayor (§8, capa 2)
    public const ADVERTENCIA = 'advertencia';

    public const VENTANA_REDUCIDA = 'ventana_reducida';

    public const BLOQUEO_TEMPORAL = 'bloqueo_temporal';

    public const BLOQUEO_PERIODO = 'bloqueo_periodo';

    protected $fillable = [
        'id_usuario',
        'id_pedido',
        'tipo',
        'penalizacion_aplicada',
        'bloqueado_hasta',
        'caducada_en',
        'fecha',
    ];

    protected $casts = [
        'bloqueado_hasta' => 'datetime',
        'caducada_en' => 'datetime',
        'fecha' => 'datetime',
    ];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido');
    }
}
