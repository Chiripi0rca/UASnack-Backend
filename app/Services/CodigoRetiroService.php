<?php

namespace App\Services;

use App\Exceptions\ErrorNegocio;
use App\Models\Pedido;
use Illuminate\Support\Carbon;

// #86 (HU-14): el código con el que el alumno recoge su pedido (§6.2).
//   nuevoPin     → 4 dígitos al crear el pedido. Lo genera el servidor, nunca el cliente.
//   tokenQr      → lo que va dentro del QR: el folio y una firma con vigencia corta, no el PIN.
//   folioDelQr   → al escanearlo, revisa la firma y la vigencia y regresa el folio.
//
// Por qué el QR no lleva el PIN: una foto de la pantalla de otro alumno no debe servir para siempre.
// El token vence en pocos minutos; la app pide uno nuevo mientras la pantalla está abierta (#87).
// El PIN queda de respaldo, para cuando la cámara del panel falla o el teléfono trae la pantalla rota.
class CodigoRetiroService
{
    // Minutos que vale cada token del QR.
    public const MINUTOS_TOKEN = 5;

    public function nuevoPin(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    // Token "TA-1234.1764950400.firma": folio, cuándo vence (segundos Unix) y la firma HMAC de ambos.
    // Nunca vale más allá de la ventana del pedido (vence_en).
    // Regresa ['token' => ..., 'expira_en' => Carbon].
    public function tokenQr(Pedido $pedido): array
    {
        $expira = now()->addMinutes(self::MINUTOS_TOKEN);
        if ($pedido->vence_en && $pedido->vence_en->lt($expira)) {
            $expira = $pedido->vence_en->copy();
        }

        $datos = $pedido->codigo_pedido.'.'.$expira->getTimestamp();

        return ['token' => $datos.'.'.$this->firma($datos), 'expira_en' => $expira];
    }

    // El folio que trae un QR válido. Con la firma alterada: 422 QR_INVALIDO; ya vencido: 422 QR_VENCIDO.
    public function folioDelQr(string $token): string
    {
        $partes = explode('.', $token);
        if (count($partes) !== 3 || ! ctype_digit($partes[1])) {
            $this->invalido();
        }

        [$folio, $expira, $firma] = $partes;
        if (! hash_equals($this->firma($folio.'.'.$expira), $firma)) {
            $this->invalido();
        }

        if (Carbon::createFromTimestamp((int) $expira)->isPast()) {
            throw new ErrorNegocio('QR_VENCIDO', 'Este código ya venció. Pide al alumno que lo vuelva a abrir.', 422);
        }

        return $folio;
    }

    // HMAC-SHA256 con la llave de la app (APP_KEY), en base64 sin caracteres raros para el QR.
    private function firma(string $datos): string
    {
        $firma = hash_hmac('sha256', $datos, (string) config('app.key'), true);

        return rtrim(strtr(base64_encode($firma), '+/', '-_'), '=');
    }

    private function invalido(): never
    {
        throw new ErrorNegocio('QR_INVALIDO', 'Este código no es de UASnack o está dañado.', 422);
    }
}
