<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Exceptions\ErrorNegocio;
use App\Models\OcupacionFranja;
use App\Services\PedidoService;
use App\Services\Stripe\CobrosStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #94 (HU-16): PedidoService::cancelarPorUsuario.
class CancelarPorUsuarioTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Event::fake([PedidoCambioEstado::class]);
        $this->crearEscenario();
    }

    // CA: antes de ACEPTADO, se cancela y se devuelve el 100 % (dispara el reembolso de la HU-10)
    public function test_cancela_antes_de_aceptado_y_devuelve_todo(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->producto->forceFill(['stock_hoy' => 3])->save();
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->with("pi_{$pedido->id}", 'acct_123', "uasnack-pedido-{$pedido->id}-reembolso", 'requested_by_customer', true)
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        app(PedidoService::class)->cancelarPorUsuario($pedido);

        $pedido->refresh();
        $this->assertSame(EstadoPedido::CanceladoPorUsuario, $pedido->estado);
        $this->assertNotNull($pedido->cancelado_en);
        $this->assertSame(EstadoPago::Reembolsado, $pedido->pagos()->first()->estado);
        $this->assertSame('85.00', $pedido->pagos()->first()->monto);
        $this->assertSame(5, $this->producto->fresh()->stock_hoy);
        $this->assertSame(0, OcupacionFranja::first()->minutos_ocupados);
        Event::assertDispatched(PedidoCambioEstado::class, fn ($e) => $e->broadcastWith()['estado'] === 'CANCELADO_POR_USUARIO');
    }

    public function test_en_voy_saliendo_se_puede_cancelar_mientras_espera(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnEspera);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        app(PedidoService::class)->cancelarPorUsuario($pedido);

        $this->assertSame(EstadoPedido::CanceladoPorUsuario, $pedido->fresh()->estado);
    }

    // CA: ya aceptado (o después) no se cancela y no se devuelve nada
    public function test_ya_aceptado_no_se_puede_cancelar(): void
    {
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldNotReceive('reembolsar'));

        foreach ([EstadoPedido::Aceptado, EstadoPedido::EnPreparacion, EstadoPedido::Listo, EstadoPedido::Rechazado] as $estado) {
            $pedido = $this->crearPedido($estado);
            try {
                app(PedidoService::class)->cancelarPorUsuario($pedido);
                $this->fail("Se canceló un pedido en {$estado->value}");
            } catch (ErrorNegocio $error) {
                $this->assertSame('NO_CANCELABLE', $error->codigo);
                $this->assertSame(409, $error->status);
                $this->assertSame($estado, $pedido->fresh()->estado);
            }
        }
    }
}
