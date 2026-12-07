<?php

namespace App\Services\Notificaciones;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// #83: manda un push con Firebase Cloud Messaging (API HTTP v1).
// Usa la cuenta de servicio del proyecto de Firebase (FCM_CREDENTIALS = ruta al .json, nunca en git)
// para pedir un token de acceso de Google, que se guarda en caché casi una hora.
// No necesita paquetes extra: el token se firma con openssl.
class EnvioFcm
{
    public const ENVIADO = 'enviado';

    public const TOKEN_INVALIDO = 'token_invalido';

    public const FALLIDO = 'fallido';

    // Sin proyecto o sin credenciales no hay push: NotificacionService pasa al siguiente canal.
    public function configurado(): bool
    {
        $ruta = config('services.fcm.credentials');

        return config('services.fcm.project_id') && $ruta && is_readable($ruta);
    }

    // $datos viaja con el aviso (codigo_pedido, estado…) para que la app abra la pantalla correcta.
    public function enviar(string $token, string $titulo, string $cuerpo, array $datos = []): string
    {
        $respuesta = Http::withToken($this->tokenDeAcceso())
            ->timeout(10)
            ->post('https://fcm.googleapis.com/v1/projects/'.config('services.fcm.project_id').'/messages:send', [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => $titulo, 'body' => $cuerpo],
                    // FCM solo acepta texto en data
                    'data' => array_map('strval', $datos),
                    'android' => ['priority' => 'high'],
                ],
            ]);

        if ($respuesta->successful()) {
            return self::ENVIADO;
        }

        // 404 UNREGISTERED o 400 INVALID_ARGUMENT del token: ese dispositivo ya no recibe nada
        $codigo = $respuesta->json('error.details.0.errorCode') ?? $respuesta->json('error.status');
        if (in_array($codigo, ['UNREGISTERED', 'INVALID_ARGUMENT'], true) || $respuesta->status() === 404) {
            return self::TOKEN_INVALIDO;
        }

        report(new \RuntimeException("FCM respondió {$respuesta->status()}: {$respuesta->body()}"));

        return self::FALLIDO;
    }

    // Token OAuth de Google para FCM (JWT firmado con la llave privada de la cuenta de servicio).
    private function tokenDeAcceso(): string
    {
        return Cache::remember('fcm:token-de-acceso', now()->addMinutes(50), function () {
            $cuenta = json_decode(file_get_contents(config('services.fcm.credentials')), true);
            $ahora = time();

            $jwt = $this->firmar([
                'iss' => $cuenta['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $ahora,
                'exp' => $ahora + 3600,
            ], $cuenta['private_key']);

            return Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw()->json('access_token');
        });
    }

    private function firmar(array $datos, string $llavePrivada): string
    {
        $base64 = fn (string $texto) => rtrim(strtr(base64_encode($texto), '+/', '-_'), '=');
        $sinFirma = $base64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$base64(json_encode($datos));

        openssl_sign($sinFirma, $firma, $llavePrivada, OPENSSL_ALGO_SHA256);

        return $sinFirma.'.'.$base64($firma);
    }
}
