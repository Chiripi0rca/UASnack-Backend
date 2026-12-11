<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Services\CodigoRetiroService;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #87 (HU-14): GET /pedidos/{codigo}/retiro.
class RetiroPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_con_el_pedido_listo_regresa_pin_qr_y_ventana(): void
    {
        $this->travelTo(now()->setTime(11, 5, 0));
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $respuesta = $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}/retiro")
            ->assertOk()
            ->assertJsonPath('datos.codigo_pedido', $pedido->codigo_pedido)
            ->assertJsonPath('datos.pin', '0420')
            ->assertJsonPath('datos.tienda.nombre', 'Cafetería Central');

        $this->assertSame('11:20', substr($respuesta->json('datos.vence_en'), 11, 5));
        // el QR que entrega se puede leer y trae el folio de este pedido
        $this->assertSame($pedido->codigo_pedido, app(CodigoRetiroService::class)->folioDelQr($respuesta->json('datos.qr')));
    }

    // §6.2: mientras se prepara, el alumno no ve el PIN
    public function test_antes_de_listo_no_hay_codigo(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::EnPreparacion);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}/retiro")
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'CODIGO_NO_DISPONIBLE');

        // y GET /pedidos/{codigo} nunca lo trae
        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertOk()
            ->assertJsonMissingPath('datos.pin');
    }

    // CA-02: vencida la ventana, el código deja de servir
    public function test_vencida_la_ventana_ya_no_hay_codigo(): void
    {
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));
        $this->travel(16)->minutes();

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}/retiro")
            ->assertStatus(409);
    }

    // CA-02: ya entregado, tampoco
    public function test_ya_entregado_no_hay_codigo(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}/retiro")
            ->assertStatus(409);
    }

    // CA-01: el código es solo del dueño del pedido
    public function test_otro_alumno_no_ve_el_codigo(): void
    {
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));
        $otro = $this->crearUsuario('Carlos', 'carlos@info.uas.edu.mx', 'usuario');

        $this->actingAs($otro)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}/retiro")
            ->assertNotFound();
    }

    public function test_el_seguimiento_trae_hasta_cuando_se_guarda(): void
    {
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertOk()
            ->assertJsonPath('datos.vence_en', $pedido->fresh()->vence_en->toIso8601String());
    }
}
