<?php

namespace App\Models;

use App\Models\Scopes\DeLaTiendaDelEncargado;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

// #143 (HU-29): un renglón de demanda_por_franja. Con el global scope (#163) el encargado solo ve su tienda.
#[ScopedBy([DeLaTiendaDelEncargado::class])]
class DemandaFranja extends Model
{
    protected $table = 'demanda_por_franja';

    public $timestamps = false;

    protected $fillable = [
        'id_tienda',
        'dia_semana',
        'franja',
        'pedidos_promedio',
        'minutos_cocina_promedio',
        'minutos_rechazados_promedio',
        'semanas',
        'actualizado_en',
    ];

    protected $casts = [
        'dia_semana' => 'integer',
        'pedidos_promedio' => 'float',
        'minutos_cocina_promedio' => 'float',
        'minutos_rechazados_promedio' => 'float',
        'semanas' => 'integer',
        'actualizado_en' => 'datetime',
    ];

    // minutos que de verdad se quisieron cocinar: lo vendido más lo que se perdió por franja llena
    public function demandaReal(): float
    {
        return $this->minutos_cocina_promedio + $this->minutos_rechazados_promedio;
    }
}
