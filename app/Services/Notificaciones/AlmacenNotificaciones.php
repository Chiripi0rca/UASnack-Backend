<?php

namespace App\Services\Notificaciones;

use App\Documents\Notificacion;
use App\Documents\SesionDispositivo;
use Illuminate\Support\Collection;

// #83: lo que NotificacionService guarda en MongoDB (tokens de dispositivo y bitácora de avisos).
// Va aparte para que las pruebas lo cambien por uno en memoria: ahí no hay Mongo.
class AlmacenNotificaciones
{
    // Un token pertenece a un solo alumno: si el teléfono cambia de cuenta, el token se mueve a la nueva.
    public function guardarToken(int $idUsuario, string $token, string $plataforma): void
    {
        SesionDispositivo::updateOrCreate(
            ['token' => $token],
            ['id_usuario' => $idUsuario, 'plataforma' => $plataforma],
        );
    }

    /** @return list<string> */
    public function tokensDe(int $idUsuario): array
    {
        return SesionDispositivo::where('id_usuario', $idUsuario)->pluck('token')->all();
    }

    // FCM dijo que el token ya no existe (app desinstalada, sesión cerrada): no se vuelve a usar.
    public function quitarToken(string $token): void
    {
        SesionDispositivo::where('token', $token)->delete();
    }

    public function registrar(int $idUsuario, array $aviso): void
    {
        Notificacion::create(['id_usuario' => $idUsuario] + $aviso);
    }

    public function bitacora(int $idUsuario): Collection
    {
        return Notificacion::where('id_usuario', $idUsuario)->orderByDesc('creado_en')->get();
    }
}
