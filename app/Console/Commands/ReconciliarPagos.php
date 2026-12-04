<?php

namespace App\Console\Commands;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\Pago;
use App\Services\PagoService;
use Illuminate\Console\Command;

// #180: compara nuestros pagos con Stripe, por si un aviso (webhook) se perdió. Corre cada 15 minutos.
//   1. Pagos "pendiente" con más de unos minutos: se le pregunta a Stripe y se corrigen (PagoService::reconciliar).
//   2. Cobros que sí se hicieron de pedidos que ya no se van a entregar (cancelados o rechazados):
//      #73 los devuelve. Normalmente ya se devolvieron al cancelar o rechazar; aquí quedan los que
//      fallaron en ese momento (Stripe caído) o los que se cobraron después de cancelarse.
class ReconciliarPagos extends Command
{
    protected $signature = 'pagos:reconciliar';

    protected $description = 'Corrige con Stripe los pagos cuyo aviso no llegó y devuelve los cobros pendientes de reembolso';

    // Pedidos que se cobraron pero ya no se van a entregar
    private const SIN_ENTREGA = [
        EstadoPedido::CanceladoSinPago,
        EstadoPedido::CanceladoPorUsuario,
        EstadoPedido::Rechazado,
    ];

    public function handle(PagoService $pagos): int
    {
        $limite = now()->subMinutes((int) config('uasnack.minutos_antes_de_reconciliar'));

        $pendientes = Pago::where('estado', EstadoPago::Pendiente)
            ->where('creado_en', '<=', $limite)
            ->orderBy('id')
            ->get();

        $corregidos = 0;
        foreach ($pendientes as $pago) {
            try {
                if (in_array($pagos->reconciliar($pago), ['pagado', 'cancelado'], true)) {
                    $corregidos++;
                }
            } catch (ErrorNegocio $error) {
                $this->warn("Pago {$pago->id}: {$error->getMessage()}");
            }
        }
        $this->info("Pagos pendientes revisados: {$pendientes->count()}, corregidos: {$corregidos}.");

        $porDevolver = Pago::where('estado', EstadoPago::Pagado)
            ->whereNull('id_reembolso')
            ->whereHas('pedido', fn ($pedido) => $pedido->withoutGlobalScopes()->whereIn('estado', self::SIN_ENTREGA))
            ->with('pedido')
            ->get();

        $devueltos = 0;
        foreach ($porDevolver as $pago) {
            try {
                if ($pagos->reembolsar($pago->pedido)) {
                    $devueltos++;

                    continue;
                }
            } catch (ErrorNegocio $error) {
                report($error);
            }

            $mensaje = "Cobro por devolver: pago {$pago->id} ({$pago->id_payment_intent}), "
                ."pedido {$pago->pedido->codigo_pedido} en {$pago->pedido->estado->value}, \${$pago->monto}.";
            $this->warn($mensaje);
            logger()->warning($mensaje);
        }
        $this->info("Cobros por devolver: {$porDevolver->count()}, devueltos: {$devueltos}.");

        return self::SUCCESS;
    }
}
