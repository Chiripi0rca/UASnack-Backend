<?php

namespace App\Documents;

use MongoDB\Laravel\Eloquent\Model;

// #120: un evento de auditoría (colección logs_actividad, §5.2): intentos de PIN fallidos (§13.4) y,
// después, franjas llenas para la demanda (HU-29). Nada se edita ni se borra.
class LogActividad extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'logs_actividad';

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $fillable = [
        'tipo',         // pin_fallido, franja_llena…
        'id_usuario',   // quién lo hizo (el encargado que tecleó el PIN, el alumno que topó la franja)
        'id_tienda',
        'datos',        // lo propio de cada tipo: folio, intentos, minutos…
    ];

    protected $casts = [
        'id_usuario' => 'integer',
        'id_tienda' => 'integer',
    ];
}
