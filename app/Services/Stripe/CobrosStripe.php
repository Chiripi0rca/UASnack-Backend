<?php

// Carpeta (namespace) de las clases que hablan con Stripe (aquí también viven CuentasStripe y TarjetasStripe).
namespace App\Services\Stripe;

// El error del proyecto: bootstrap/app.php lo convierte en { error: { codigo, mensaje } }.
use App\Exceptions\ErrorNegocio;
// Excepción base de Stripe: todas sus fallas (sin red, llave mala, datos rechazados) heredan de ella.
use Stripe\Exception\ApiErrorException;
// Cliente de la API de Stripe: desde él se hacen todas las llamadas.
use Stripe\StripeClient;

// Lo único que habla con la API de Stripe para COBRAR un pedido (#61).
// Va aparte de PagoService, igual que CuentasStripe y TarjetasStripe, para que las pruebas lo simulen.
// Todo lo de aquí pasa en la cuenta de la TIENDA (cobro directo, §9.3):
// por eso cada llamada lleva stripe_account.
class CobrosStripe
{
    // Copia una tarjeta guardada del alumno (vive en la cuenta de la plataforma) a la cuenta de la tienda.
    // Hace falta porque el cobro nace en la tienda, y Stripe solo cobra con tarjetas de esa misma cuenta.
    //   $idCliente → cliente del alumno en la plataforma (cus_…)
    //   $idMetodo  → la tarjeta guardada (pm_…)
    //   $idCuenta  → la cuenta de la tienda (acct_…)
    // Regresa el id de la copia (otro pm_…), que solo sirve en esa tienda.
    public function copiarTarjeta(string $idCliente, string $idMetodo, string $idCuenta): string
    {
        // Le pide a Stripe crear, en la cuenta de la tienda, una copia de la tarjeta de ese cliente.
        $copia = $this->llamar(fn (StripeClient $stripe) => $stripe->paymentMethods->create(
            ['customer' => $idCliente, 'payment_method' => $idMetodo],
            ['stripe_account' => $idCuenta],
        ));

        // Regresa solo el id de la copia.
        return $copia->id;
    }

    // Crea el cobro (PaymentIntent) directo en la cuenta de la tienda.
    //   $datos    → lo que arma PagoService: monto en centavos, moneda, comisión, tarjeta…
    //   $idCuenta → la cuenta de la tienda (acct_…)
    //   $clave    → llave de idempotencia (#75): si la misma petición se repite (reintento por red,
    //               doble toque), Stripe regresa el MISMO cobro en vez de crear otro.
    // Regresa:
    //   id            → pi_…, se guarda en pagos.id_payment_intent
    //   client_secret → va a la app para que confirme el cobro con el SDK de Stripe
    public function crearIntento(array $datos, string $idCuenta, string $clave): array
    {
        // Le pide a Stripe crear el cobro en la cuenta de la tienda, con su llave de idempotencia.
        $intento = $this->llamar(fn (StripeClient $stripe) => $stripe->paymentIntents->create(
            $datos,
            ['stripe_account' => $idCuenta, 'idempotency_key' => $clave],
        ));

        // Regresa solo lo que se necesita, como arreglo simple (más fácil de simular en las pruebas).
        return ['id' => $intento->id, 'client_secret' => $intento->client_secret];
    }

    // Vuelve a pedir un cobro ya creado (#148). Se usa cuando la app repite POST /pedidos con la misma
    // clave: el client_secret no se guarda en nuestra base, así que se le pregunta a Stripe.
    // Regresa lo mismo que crearIntento.
    public function obtenerIntento(string $idIntento, string $idCuenta): array
    {
        $intento = $this->llamar(fn (StripeClient $stripe) => $stripe->paymentIntents->retrieve(
            $idIntento,
            [],
            ['stripe_account' => $idCuenta],
        ));

        return ['id' => $intento->id, 'client_secret' => $intento->client_secret];
    }

    // #180: cómo va un cobro según Stripe, para reconciliar cuando un aviso (webhook) no llegó.
    // Regresa lo mismo que trae el aviso payment_intent.* en data.object, así PagoService lo atiende igual:
    //   status          → requires_payment_method | requires_action | processing | succeeded | canceled …
    //   amount_received → cuánto cobró de verdad, en centavos
    //   latest_charge   → el cargo (ch_…), si ya hubo
    public function consultarIntento(string $idIntento, string $idCuenta): array
    {
        $intento = $this->llamar(fn (StripeClient $stripe) => $stripe->paymentIntents->retrieve(
            $idIntento,
            [],
            ['stripe_account' => $idCuenta],
        ));

        return [
            'id' => $intento->id,
            'status' => $intento->status,
            'amount_received' => (int) $intento->amount_received,
            'latest_charge' => is_string($intento->latest_charge) ? $intento->latest_charge : null,
        ];
    }

    // #180: cancela un cobro que el alumno nunca pagó, para que ya no se pueda pagar después de que
    // su pedido se canceló. Regresa false si Stripe ya no deja cancelarlo (porque ya se cobró o se está
    // cobrando): en ese caso el pedido NO se cancela y la reconciliación lo da por pagado.
    public function cancelarIntento(string $idIntento, string $idCuenta): bool
    {
        try {
            $this->llamar(fn (StripeClient $stripe) => $stripe->paymentIntents->cancel(
                $idIntento,
                [],
                ['stripe_account' => $idCuenta],
            ), noCancelable: true);

            return true;
        } catch (CobroNoCancelable) {
            return false;
        }
    }

    // #73: devuelve el cobro completo a la tarjeta del alumno, en la cuenta de la tienda (cobro directo).
    //   $idIntento → el cobro original (pi_…)
    //   $idCuenta  → la cuenta de la tienda (acct_…)
    //   $clave     → llave de idempotencia: aunque se pida dos veces, Stripe hace un solo reembolso
    //   $motivo    → requested_by_customer (el alumno canceló) o null (la tienda lo rechazó)
    //   $conComision → el cobro llevó comisión de plataforma (application_fee_amount)
    // refund_application_fee: la plataforma también regresa su comisión; si no, la tienda pagaría
    // la comisión de un pedido que no vendió. Solo se manda si el cobro tuvo comisión: con
    // UASNACK_COMISION_PCT=0 no la hay y Stripe rechaza el reembolso si se pide devolverla.
    // Regresa id (re_…) y status: succeeded | pending | requires_action | failed | canceled.
    public function reembolsar(string $idIntento, string $idCuenta, string $clave, ?string $motivo = null, bool $conComision = true): array
    {
        $datos = ['payment_intent' => $idIntento];
        if ($conComision) {
            $datos['refund_application_fee'] = true;
        }
        if ($motivo) {
            $datos['reason'] = $motivo;
        }

        $reembolso = $this->llamar(fn (StripeClient $stripe) => $stripe->refunds->create(
            $datos,
            ['stripe_account' => $idCuenta, 'idempotency_key' => $clave],
        ));

        return ['id' => $reembolso->id, 'status' => $reembolso->status];
    }

    // Hace la llamada a Stripe y convierte cualquier falla en el error del proyecto.
    // Es una copia del llamar() de CuentasStripe y TarjetasStripe: la app recibe los mismos códigos
    // de error venga de donde venga la falla.
    // $llamada es una función que recibe el cliente de Stripe y hace la petición.
    // $noCancelable (#180): al cancelar, que Stripe diga "ya no se puede" no es una falla: se avisa con
    // CobroNoCancelable para que cancelarIntento() regrese false.
    private function llamar(callable $llamada, bool $noCancelable = false): mixed
    {
        // Lee STRIPE_SECRET del .env (a través de config/services.php).
        $llave = config('services.stripe.secret');

        // Si la llave no está puesta en el servidor, no tiene caso intentar: avisa con 503.
        if (! $llave) {
            throw new ErrorNegocio(
                'STRIPE_SIN_CONFIGURAR',
                'Los pagos todavía no están configurados en el servidor.',
                503,
            );
        }

        // try: intenta la llamada. Si Stripe lanza un error, salta al catch en vez de tronar la app.
        try {
            // Crea el cliente de Stripe con la llave y ejecuta la llamada que nos pasaron.
            return $llamada(new StripeClient($llave));
        } catch (ApiErrorException $error) {
            // "payment_intent_unexpected_state": el cobro ya se pagó, se está pagando o ya se canceló
            if ($noCancelable && $error->getStripeCode() === 'payment_intent_unexpected_state') {
                throw new CobroNoCancelable();
            }

            // Guarda el detalle técnico en el log del servidor (el alumno no lo ve).
            report($error);

            // Responde con el formato de siempre: 502 = el servicio de afuera (Stripe) falló.
            throw new ErrorNegocio(
                'STRIPE_NO_DISPONIBLE',
                'No pudimos conectar con el servicio de pagos. Intenta de nuevo en un momento.',
                502,
            );
        }
    }
}

// #180: Stripe ya no deja cancelar el cobro (ya se pagó o se está pagando). Solo se usa dentro de esta clase.
class CobroNoCancelable extends \RuntimeException
{
}
