<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Events\PedidoListo;
use App\Exceptions\ErrorNegocio;
use App\Jobs\EnviarPushNotificacion;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #82 (HU-13): PedidoService::marcarListo y el push de "pedido listo".
class PedidoListoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_marcar_listo_pasa_a_listo_y_arranca_la_ventana(): void
    {
        Event::fake([PedidoCambioEstado::class, PedidoListo::class]);
        $this->travelTo(now()->setTime(11, 5));

        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->assertSame(EstadoPedido::Listo, $pedido->fresh()->estado);
        $this->assertSame('11:05', $pedido->fresh()->listo_en->format('H:i'));
        Event::assertDispatched(PedidoListo::class);
        Event::assertDispatched(PedidoCambioEstado::class, fn ($e) => $e->broadcastWith()['estado'] === 'LISTO');
    }

    // CA-01 y CA-03: el push sale al pasar a LISTO, con el folio y la tienda
    public function test_al_pasar_a_listo_se_encola_el_push_con_folio_tienda_y_minutos(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnPreparacion);

        app(PedidoService::class)->marcarListo($pedido);

        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->idUsuario === $this->alumno->id
            && $job->plantilla === 'pedido_listo'
            && $job->datos === ['codigo_pedido' => $pedido->codigo_pedido, 'tienda' => 'Cafetería Central', 'minutos' => 15]);
    }

    public function test_solo_un_pedido_en_preparacion_puede_pasar_a_listo(): void
    {
        Event::fake([PedidoListo::class]);

        $this->expectException(ErrorNegocio::class);
        try {
            app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::Aceptado));
        } finally {
            Event::assertNotDispatched(PedidoListo::class);
            Queue::assertNotPushed(EnviarPushNotificacion::class);
        }
    }
}
