<?php

namespace App\Console\Commands;

use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\Pedido;
use App\Services\PagoService;
use App\Services\PedidoService;
use Illuminate\Console\Command;

// #180: cancela los pedidos que se quedaron sin pagar y devuelve lo que apartaron (stock y cocina),
// para que otros alumnos puedan usarlo. Corre cada minuto (routes/console.php).
//
// Antes de cancelar le pregunta a Stripe: si el alumno sí pagó pero el aviso no llegó, el pedido se da
// por pagado en lugar de cancelarse. Si no pagó, el cobro se cancela en Stripe para que ya no se pueda
// pagar un pedido cancelado.
class LimpiarPedidosPendientes extends Command
{
    protected $signature = 'pedidos:limpiar-pendientes';

    protected $description = 'Cancela los pedidos sin pagar y devuelve su stock y su cupo de cocina';

    public function handle(PedidoService $pedidos, PagoService $pagos): int
    {
        $limite = now()->subMinutes((int) config('uasnack.minutos_para_pagar'));

        $vencidos = Pedido::withoutGlobalScopes()
            ->where('estado', EstadoPedido::PendientePago)
            ->where('creado_en', '<=', $limite)
            ->orderBy('id')
            ->get();

        $cancelados = 0;
        foreach ($vencidos as $pedido) {
            try {
                if ($this->cancelar($pedido, $pedidos, $pagos)) {
                    $cancelados++;
                }
            } catch (ErrorNegocio $error) {
                // Stripe no respondió: este pedido se vuelve a intentar en el siguiente minuto
                $this->warn("Pedido {$pedido->codigo_pedido}: {$error->getMessage()}");
            }
        }

        $this->info("Pedidos sin pagar cancelados: {$cancelados} de {$vencidos->count()}.");

        return self::SUCCESS;
    }

    private function cancelar(Pedido $pedido, PedidoService $pedidos, PagoService $pagos): bool
    {
        $pago = $pedido->pagos()->latest('id')->first();

        if ($pago) {
            $estado = $pagos->reconciliar($pago);

            // Sí pagó (el aviso se perdió), Stripe lo está cobrando o cobró otra cantidad: no se cancela
            if (in_array($estado, ['pagado', 'procesando', 'revisar'], true)) {
                return false;
            }

            // Ya cancelado en Stripe no hace falta cancelarlo otra vez. Si Stripe no deja, es que se
            // acaba de cobrar: se deja para el siguiente minuto, que lo dará por pagado.
            if ($estado !== 'cancelado' && ! $pagos->cancelarCobro($pago)) {
                return false;
            }
        }

        return $pedidos->cancelarSinPago($pedido);
    }
}
