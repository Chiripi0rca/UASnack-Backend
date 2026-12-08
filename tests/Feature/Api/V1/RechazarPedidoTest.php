<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Exceptions\ErrorNegocio;
use App\Jobs\EnviarPushNotificacion;
use App\Models\OcupacionFranja;
use App\Services\PedidoService;
use App\Services\Stripe\CobrosStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #114 (HU-22): PedidoService::rechazar con motivo de lista cerrada.
class RechazarPedidoTest extends TestCase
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

    // CA-01 y CA-02: con motivo de la lista, rechaza, devuelve el dinero, el stock y la cocina
    public function test_rechazar_guarda_el_motivo_devuelve_el_dinero_y_lo_apartado(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->producto->forceFill(['stock_hoy' => 3])->save();
        $this->esperarReembolso($pedido->id);

        app(PedidoService::class)->rechazar($pedido, 'sin_insumos');

        $pedido->refresh();
        $this->assertSame(EstadoPedido::Rechazado, $pedido->estado);
        $this->assertSame('sin_insumos', $pedido->motivo_rechazo);
        $this->assertNotNull($pedido->cancelado_en);
        $this->assertSame(EstadoPago::Reembolsado, $pedido->pagos()->first()->estado);
        $this->assertSame(5, $this->producto->fresh()->stock_hoy);       // regresan las 2 tortas
        $this->assertSame(0, OcupacionFranja::first()->minutos_ocupados); // y sus 12 minutos de cocina
        Event::assertDispatched(PedidoCambioEstado::class, fn ($e) => $e->broadcastWith()['estado'] === 'RECHAZADO');
        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->plantilla === 'pedido_rechazado');
    }

    public function test_un_pedido_aceptado_todavia_se_puede_rechazar(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Aceptado);
        $this->esperarReembolso($pedido->id);

        app(PedidoService::class)->rechazar($pedido, 'cierre_anticipado');

        $this->assertSame(EstadoPedido::Rechazado, $pedido->fresh()->estado);
    }

    // CA-03: ya en preparación (o después) no se rechaza
    public function test_no_se_puede_rechazar_en_preparacion_ni_despues(): void
    {
        foreach ([EstadoPedido::EnPreparacion, EstadoPedido::Listo, EstadoPedido::Entregado] as $estado) {
            $pedido = $this->crearPedido($estado);
            try {
                app(PedidoService::class)->rechazar($pedido, 'sin_insumos');
                $this->fail("Se rechazó un pedido en {$estado->value}");
            } catch (ErrorNegocio $error) {
                $this->assertSame(409, $error->status);
                $this->assertSame($estado, $pedido->fresh()->estado);
            }
        }
    }

    // CA-01: lista cerrada, no texto libre
    public function test_un_motivo_fuera_de_la_lista_responde_422(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);

        try {
            app(PedidoService::class)->rechazar($pedido, 'me cayó mal');
            $this->fail('Se aceptó un motivo libre');
        } catch (ErrorNegocio $error) {
            $this->assertSame('MOTIVO_INVALIDO', $error->codigo);
            $this->assertSame(EstadoPedido::Pagado, $pedido->fresh()->estado);
        }
    }

    // Si Stripe está caído el rechazo se queda; el dinero lo devuelve después pagos:reconciliar
    public function test_si_stripe_falla_el_pedido_queda_rechazado_y_el_cobro_pendiente_de_devolver(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->andThrow(new ErrorNegocio('STRIPE_NO_DISPONIBLE', 'Sin conexión.', 502)));

        app(PedidoService::class)->rechazar($pedido, 'no_alcanza_hora');

        $this->assertSame(EstadoPedido::Rechazado, $pedido->fresh()->estado);
        $this->assertSame(EstadoPago::Pagado, $pedido->pagos()->first()->estado);
    }

    private function esperarReembolso(int $idPedido): void
    {
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->withArgs(fn ($pi) => $pi === "pi_{$idPedido}")
            ->andReturn(['id' => "re_{$idPedido}", 'status' => 'succeeded']));
    }
}
