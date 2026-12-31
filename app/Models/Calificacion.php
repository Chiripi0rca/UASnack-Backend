<?php

namespace App\Models;

use App\Models\Scopes\DeLaTiendaDelEncargado;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// #133 (HU-19): la calificación que un alumno le dio a un pedido entregado.
// Con el global scope (#163) el encargado solo ve las de su tienda.
#[ScopedBy([DeLaTiendaDelEncargado::class])]
class Calificacion extends Model
{
    protected $table = 'calificaciones';

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    public const MIN_ESTRELLAS = 1;

    public const MAX_ESTRELLAS = 5;

    protected $fillable = [
        'id_pedido',
        'id_usuario',
        'id_tienda',
        'estrellas',
        'comentario',
    ];

    protected $casts = [
        'estrellas' => 'integer',
        'creado_en' => 'datetime',
    ];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido');
    }
}
