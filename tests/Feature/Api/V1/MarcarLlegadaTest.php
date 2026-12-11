<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Exceptions\ErrorNegocio;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #90 (HU-15): PedidoService::marcarLlegada, el aviso "ya llegué".
class MarcarLlegadaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    // CA-01 y CA-03: con el pedido aceptado o en preparación sella la hora y no cambia el estado
    public function test_sella_la_llegada_sin_cambiar_el_estado(): void
    {
        Event::fake([PedidoCambioEstado::class]);

        foreach ([EstadoPedido::Aceptado, EstadoPedido::EnPreparacion] as $estado) {
            $pedido = app(PedidoService::class)->marcarLlegada($this->crearPedido($estado));

            $this->assertSame($estado, $pedido->fresh()->estado);
            $this->assertNotNull($pedido->fresh()->llego_en);
        }

        // CA-02: el panel se entera por el canal de la tienda
        Event::assertDispatchedTimes(PedidoCambioEstado::class, 2);
    }

    public function test_avisar_dos_veces_conserva_la_primera_hora(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnPreparacion);
        $this->travelTo(now()->setTime(11, 0));
        app(PedidoService::class)->marcarLlegada($pedido);

        $this->travel(3)->minutes();
        app(PedidoService::class)->marcarLlegada($pedido);

        $this->assertSame('11:00', $pedido->fresh()->llego_en->format('H:i'));
    }

    // CA-01: antes de que la tienda lo acepte, o ya listo o terminado, no se puede
    public function test_en_otros_estados_no_se_puede(): void
    {
        foreach ([EstadoPedido::Pagado, EstadoPedido::EnEspera, EstadoPedido::Listo, EstadoPedido::Entregado, EstadoPedido::Rechazado] as $estado) {
            $pedido = $this->crearPedido($estado);

            try {
                app(PedidoService::class)->marcarLlegada($pedido);
                $this->fail("En {$estado->value} no debería poder avisar");
            } catch (ErrorNegocio $error) {
                $this->assertSame('NO_PUEDE_AVISAR_LLEGADA', $error->codigo);
                $this->assertNull($pedido->fresh()->llego_en);
            }
        }
    }
}
