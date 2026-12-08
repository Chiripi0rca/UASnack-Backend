<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\Rol;
use App\Services\Stripe\CobrosStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #95 (HU-16): POST /pedidos/{codigo}/cancelar.
class CancelarPedidoEndpointTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_cancela_y_responde_el_pedido_cancelado_con_reembolso(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->actingAs($this->alumno)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/cancelar")
            ->assertOk()
            ->assertJsonPath('datos.codigo_pedido', $pedido->codigo_pedido)
            ->assertJsonPath('datos.estado', 'CANCELADO_POR_USUARIO')
            ->assertJsonPath('datos.puede_cancelar', false)
            ->assertJsonPath('datos.reembolsado', true);
    }

    public function test_ya_aceptado_responde_409_no_cancelable(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Aceptado);

        $this->actingAs($this->alumno)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/cancelar")
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'NO_CANCELABLE');
    }

    // Nadie cancela el pedido de otro
    public function test_el_pedido_de_otro_alumno_responde_404_y_no_se_toca(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $otro = $this->crearUsuario('Carla', 'carla@info.uas.edu.mx', Rol::USUARIO);

        $this->actingAs($otro)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/cancelar")->assertNotFound();
        $this->assertSame(EstadoPedido::Pagado, $pedido->fresh()->estado);
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->postJson('/api/v1/pedidos/TA-0000/cancelar')->assertUnauthorized();
    }
}
