<?php

namespace App\Jobs;

use App\Models\Usuario;
use App\Services\NotificacionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// #83: manda un aviso al alumno desde la cola (push, o correo si no hay push). Lo encola
// NotificacionService::notificar. Si FCM o el correo fallan, se reintenta sin tocar el pedido.
class EnviarPushNotificacion implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(
        public int $idUsuario,
        public string $plantilla,
        public array $datos = [],
    ) {
    }

    public function handle(NotificacionService $notificaciones): void
    {
        $usuario = Usuario::find($this->idUsuario);

        if ($usuario) {
            $notificaciones->entregar($usuario, $this->plantilla, $this->datos);
        }
    }
}
