<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Jobs\EnviarPushNotificacion;
use App\Models\IncidenciaNoshow;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #116 (HU-17): PedidoService::expirarVencidos y el comando pedidos:expirar.
class ExpirarPedidosTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->travelTo('2026-10-14 11:00:00');
    }

    public function test_al_vencer_la_ventana_pasa_a_no_recogido_con_falta(): void
    {
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->travel(15)->minutes();
        $this->artisan('pedidos:expirar')->assertSuccessful();

        $this->assertSame(EstadoPedido::NoRecogido, $pedido->fresh()->estado);
        $falta = IncidenciaNoshow::sole();
        $this->assertSame($pedido->id, $falta->id_pedido);
        $this->assertSame($this->alumno->id, $falta->id_usuario);

        // se le avisa al alumno (además del aviso de "listo")
        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->plantilla === 'pedido_no_recogido');
    }

    public function test_dentro_de_la_ventana_no_lo_toca(): void
    {
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->travel(14)->minutes();
        $this->artisan('pedidos:expirar')->assertSuccessful();

        $this->assertSame(EstadoPedido::Listo, $pedido->fresh()->estado);
        $this->assertSame(0, IncidenciaNoshow::count());
    }

    // un pedido ya entregado nunca se vuelve no recogido
    public function test_los_entregados_no_se_tocan(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $pedido->forceFill(['vence_en' => now()->subHour()])->save();

        $this->assertSame(0, app(PedidoService::class)->expirarVencidos());
        $this->assertSame(EstadoPedido::Entregado, $pedido->fresh()->estado);
    }

    // correrlo dos veces no cuenta dos faltas
    public function test_correrlo_dos_veces_es_una_falta(): void
    {
        app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));
        $this->travel(20)->minutes();

        $this->assertSame(1, app(PedidoService::class)->expirarVencidos());
        $this->assertSame(0, app(PedidoService::class)->expirarVencidos());
        $this->assertSame(1, IncidenciaNoshow::count());
    }
}
