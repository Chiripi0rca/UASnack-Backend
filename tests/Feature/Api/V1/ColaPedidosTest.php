<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\Rol;
use App\Models\Tienda;
use App\Services\Stripe\CobrosStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #112 (HU-21, HU-22): GET /tienda/pedidos y las transiciones del panel.
class ColaPedidosTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    // CA: ver qué pidieron y para qué hora
    public function test_la_cola_trae_los_activos_con_lo_que_lleva_y_la_hora(): void
    {
        $nuevo = $this->crearPedido(EstadoPedido::Pagado);
        $nuevo->detalle()->first()->forceFill([
            'extras' => [['id' => '1', 'nombre' => 'Queso extra', 'precio' => 10]],
            'quitables' => [['id' => '2', 'nombre' => 'Sin cebolla']],
        ])->save();
        $this->crearPedido(EstadoPedido::EnPreparacion);
        $this->crearPedido(EstadoPedido::Entregado);
        $this->crearPedido(EstadoPedido::PendientePago);

        $respuesta = $this->actingAs($this->encargado)->getJson('/api/v1/tienda/pedidos')->assertOk();

        $this->assertCount(2, $respuesta->json('datos'));
        $this->assertSame($this->tienda->id, $respuesta->json('meta.id_tienda'));
        $pedido = collect($respuesta->json('datos'))->firstWhere('codigo_pedido', $nuevo->codigo_pedido);
        $this->assertSame('PAGADO', $pedido['estado']);
        $this->assertSame('11:00', $pedido['franja_inicio']);
        $this->assertSame('Ana P.', $pedido['alumno']);
        $this->assertSame(['producto' => 'Torta', 'cantidad' => 2, 'extras' => ['Queso extra'], 'quitables' => ['Sin cebolla']], $pedido['lineas'][0]);
        $this->assertFalse($pedido['llego']);
        // §13.8: ni correo ni teléfono ni PIN
        $this->assertStringNotContainsString('ana@info', $respuesta->getContent());
        $this->assertStringNotContainsString('6671234567', $respuesta->getContent());
        $this->assertArrayNotHasKey('pin_retiro', $pedido);
    }

    public function test_se_puede_filtrar_por_estado(): void
    {
        $this->crearPedido(EstadoPedido::Pagado);
        $listo = $this->crearPedido(EstadoPedido::Listo);

        $this->actingAs($this->encargado)->getJson('/api/v1/tienda/pedidos?estado=LISTO')
            ->assertOk()
            ->assertJsonCount(1, 'datos')
            ->assertJsonPath('datos.0.codigo_pedido', $listo->codigo_pedido);

        $this->actingAs($this->encargado)->getJson('/api/v1/tienda/pedidos?estado=INVENTADO')->assertUnprocessable();
    }

    // §13.1: cada tienda ve solo lo suyo
    public function test_no_aparecen_los_pedidos_de_otra_tienda(): void
    {
        [$otraTienda] = $this->otraTienda();
        $this->crearPedido(EstadoPedido::Pagado, tienda: $otraTienda);

        $this->actingAs($this->encargado)->getJson('/api/v1/tienda/pedidos')->assertOk()->assertJsonCount(0, 'datos');
    }

    // CA: cambiar el estado desde el panel, paso por paso
    public function test_aceptar_preparar_y_listo_mueven_el_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $base = "/api/v1/tienda/pedidos/{$pedido->codigo_pedido}";
        $this->actingAs($this->encargado);

        $this->postJson("{$base}/aceptar")->assertOk()->assertJsonPath('datos.estado', 'ACEPTADO');
        $this->postJson("{$base}/preparar")->assertOk()->assertJsonPath('datos.estado', 'EN_PREPARACION');
        $this->postJson("{$base}/listo")->assertOk()->assertJsonPath('datos.estado', 'LISTO');

        // Ya está listo: no se puede volver a aceptar
        $this->postJson("{$base}/aceptar")->assertStatus(409)->assertJsonPath('error.codigo', 'ESTADO_NO_PERMITIDO');
    }

    public function test_rechazar_con_motivo_de_la_lista(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->actingAs($this->encargado)
            ->postJson("/api/v1/tienda/pedidos/{$pedido->codigo_pedido}/rechazar", ['motivo' => 'sin_insumos'])
            ->assertOk()
            ->assertJsonPath('datos.estado', 'RECHAZADO')
            ->assertJsonPath('datos.motivo_rechazo', 'sin_insumos');
    }

    public function test_rechazar_sin_motivo_o_con_texto_libre_responde_422(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $url = "/api/v1/tienda/pedidos/{$pedido->codigo_pedido}/rechazar";
        $this->actingAs($this->encargado);

        $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['motivo'], 'error.campos');
        $this->postJson($url, ['motivo' => 'no quiero'])->assertUnprocessable();
        $this->assertSame(EstadoPedido::Pagado, $pedido->fresh()->estado);
    }

    public function test_no_se_puede_mover_un_pedido_de_otra_tienda(): void
    {
        [$otraTienda] = $this->otraTienda();
        $ajeno = $this->crearPedido(EstadoPedido::Pagado, tienda: $otraTienda);

        $this->actingAs($this->encargado)
            ->postJson("/api/v1/tienda/pedidos/{$ajeno->codigo_pedido}/aceptar")
            ->assertNotFound();
        $this->assertSame(EstadoPedido::Pagado, $ajeno->fresh()->estado);
    }

    public function test_un_alumno_no_entra_a_la_cola(): void
    {
        $this->actingAs($this->alumno)->getJson('/api/v1/tienda/pedidos')->assertForbidden();
    }

    private function otraTienda(): array
    {
        $duenia = $this->crearUsuario('Dora', 'dora@info.uas.edu.mx', Rol::ENCARGADO_TIENDA);
        $tienda = Tienda::create([
            'nombre' => 'Otra tienda',
            'id_facultad' => $this->tienda->id_facultad,
            'id_dueno' => $duenia->id,
            'cupo_bajo_demanda' => 3,
            'umbral_espera_min' => 15,
        ]);

        return [$tienda, $duenia];
    }
}
