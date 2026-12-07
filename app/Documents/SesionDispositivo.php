<?php

namespace App\Documents;

use MongoDB\Laravel\Eloquent\Model;

// #83: un teléfono (o navegador) del alumno que puede recibir push (colección sesiones_dispositivo, §10).
// Un renglón por token de FCM. Lo guarda POST /auth/dispositivos (#84) al iniciar sesión.
class SesionDispositivo extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'sesiones_dispositivo';

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $fillable = [
        'id_usuario',
        'token',        // token de FCM del dispositivo
        'plataforma',   // android | web
    ];

    protected $casts = [
        'id_usuario' => 'integer',
    ];
}
