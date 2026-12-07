<?php

namespace App\Services;

use App\Jobs\EnviarPushNotificacion;
use App\Mail\AvisoPedidoMail;
use App\Models\Usuario;
use App\Services\Notificaciones\AlmacenNotificaciones;
use App\Services\Notificaciones\EnvioFcm;
use App\Services\Notificaciones\Plantillas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

// Avisos al alumno (§10). #83 (José Ángel).
//   notificar      → encola el aviso; nunca detiene la transacción del pedido (si FCM tarda, no importa)
//   registrarToken → guarda el token de FCM del dispositivo (lo llama POST /auth/dispositivos, #84)
//   bitacora       → todo lo que se le avisó a un alumno: lo que defiende una falta
//   entregar       → lo corre la cola: resuelve la escalera de canales y anota el resultado
//
// Escalera de canales (§10.1): 1) push a cada dispositivo registrado → 2) el estado en vivo de la
// pantalla de seguimiento (Reverb, #78; no pasa por aquí) → 3) correo institucional si no hubo push.
class NotificacionService
{
    public function __construct(
        private AlmacenNotificaciones $almacen,
        private EnvioFcm $fcm,
    ) {
    }

    // $plantilla: una de Plantillas (pedido_listo…). $datos: codigo_pedido, tienda… (llenan el texto y
    // viajan con el push para que la app abra el pedido).
    public function notificar(Usuario $usuario, string $plantilla, array $datos = []): void
    {
        Plantillas::texto($plantilla, $datos); // una plantilla mal escrita truena aquí, no en la cola

        EnviarPushNotificacion::dispatch($usuario->id, $plantilla, $datos)->afterCommit();
    }

    // Un token por dispositivo. Si el alumno vuelve a iniciar sesión en el mismo teléfono no se duplica.
    public function registrarToken(Usuario $usuario, string $token, string $plataforma): void
    {
        $this->almacen->guardarToken($usuario->id, $token, $plataforma);
    }

    public function bitacora(Usuario $usuario): Collection
    {
        return $this->almacen->bitacora($usuario->id);
    }

    // Lo llama EnviarPushNotificacion desde la cola. Regresa el canal que se usó: push, correo o ninguno.
    public function entregar(Usuario $usuario, string $plantilla, array $datos): string
    {
        [$titulo, $cuerpo] = Plantillas::texto($plantilla, $datos);

        $canal = $this->porPush($usuario, $titulo, $cuerpo, $plantilla, $datos) ? 'push' : null;

        if (! $canal && $usuario->correo_institucional) {
            Mail::to($usuario->correo_institucional)->send(new AvisoPedidoMail($usuario->nombre, $titulo, $cuerpo));
            $canal = 'correo';
        }

        $this->almacen->registrar($usuario->id, [
            'plantilla' => $plantilla,
            'canal' => $canal ?? 'ninguno',
            'resultado' => $canal ? 'enviado' : 'fallido',
            'titulo' => $titulo,
            'cuerpo' => $cuerpo,
            'datos' => $datos,
        ]);

        return $canal ?? 'ninguno';
    }

    // true si el push llegó a FCM para al menos un dispositivo. Los tokens que FCM ya no reconoce se borran.
    private function porPush(Usuario $usuario, string $titulo, string $cuerpo, string $plantilla, array $datos): bool
    {
        if (! $this->fcm->configurado()) {
            return false;
        }

        $alguno = false;
        foreach ($this->almacen->tokensDe($usuario->id) as $token) {
            $resultado = $this->fcm->enviar($token, $titulo, $cuerpo, ['plantilla' => $plantilla] + $datos);

            if ($resultado === EnvioFcm::TOKEN_INVALIDO) {
                $this->almacen->quitarToken($token);
            }
            $alguno = $alguno || $resultado === EnvioFcm::ENVIADO;
        }

        return $alguno;
    }
}
