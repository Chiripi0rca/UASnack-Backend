<?php

namespace App\Documents;

use MongoDB\Laravel\Eloquent\Model;

// #83: cada aviso que se le mandó (o se intentó mandar) a un alumno (colección notificaciones, §10).
// Es la bitácora que permite defender una falta: "sí te avisamos, a esta hora y por este canal".
// Nada se edita ni se borra.
class Notificacion extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'notificaciones';

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $fillable = [
        'id_usuario',
        'plantilla',    // pedido_listo, pedido_aceptado…
        'canal',        // push | correo | ninguno
        'resultado',    // enviado | fallido
        'titulo',
        'cuerpo',
        'datos',        // codigo_pedido, tienda…
    ];

    protected $casts = [
        'id_usuario' => 'integer',
    ];
}
