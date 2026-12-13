<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #91 (HU-15): POST /pedidos/{codigo}/llegue.
class AvisoLlegadaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_el_alumno_avisa_y_la_tienda_lo_ve(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnPreparacion);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertJsonPath('datos.puede_avisar_llegada', true);

        $this->actingAs($this->alumno)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/llegue")
            ->assertOk()
            ->assertJsonPath('datos.estado', 'EN_PREPARACION')
            ->assertJsonPath('datos.puede_avisar_llegada', false)
            ->assertJsonPath('datos.linea_de_tiempo.llego_en', fn ($hora) => $hora !== null);

        // CA-02: en la Cola del panel sale marcado
        $this->actingAs($this->encargado)->getJson('/api/v1/tienda/pedidos')
            ->assertOk()
            ->assertJsonPath('datos.0.llego', true);
    }

    public function test_antes_de_aceptado_responde_409(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);

        $this->actingAs($this->alumno)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/llegue")
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'NO_PUEDE_AVISAR_LLEGADA');
    }

    public function test_un_pedido_ajeno_responde_404(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnPreparacion);
        $otro = $this->crearUsuario('Carlos', 'carlos@info.uas.edu.mx', 'usuario');

        $this->actingAs($otro)->postJson("/api/v1/pedidos/{$pedido->codigo_pedido}/llegue")
            ->assertNotFound();
        $this->assertNull($pedido->fresh()->llego_en);
    }
}
