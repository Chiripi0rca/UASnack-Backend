<?php

namespace App\Models;

use App\Models\Scopes\DeLaTiendaDelEncargado;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// #123 (HU-27): un renglón de cortes_caja. Con el global scope (#163) el encargado solo ve los de su tienda.
#[ScopedBy([DeLaTiendaDelEncargado::class])]
class CorteCaja extends Model
{
    protected $table = 'cortes_caja';

    public $timestamps = false;

    protected $fillable = [
        'id_tienda',
        'fecha',
        'total_vendido',
        'pedidos_entregados',
        'pedidos_no_recogidos',
        'monto_reembolsado',
        'cerrado_en',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'total_vendido' => 'decimal:2',
        'monto_reembolsado' => 'decimal:2',
        'pedidos_entregados' => 'integer',
        'pedidos_no_recogidos' => 'integer',
        'cerrado_en' => 'datetime',
    ];

    public function tienda(): BelongsTo
    {
        return $this->belongsTo(Tienda::class, 'id_tienda');
    }
}
