<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Models\Rol;
use App\Services\PedidoService;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #78 (HU-12): canal privado pedido.{codigo} en Reverb.
// La autorización se prueba de verdad contra POST /api/v1/broadcasting/auth (sin conectarse a Reverb:
// firmar la suscripción no necesita red).
class CanalPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();

        // En las pruebas el broadcaster es "null", que no autoriza nada: se usa reverb con llaves falsas
        // y se vuelven a registrar los canales en él.
        config([
            'broadcasting.connections.reverb.key' => 'llave',
            'broadcasting.connections.reverb.secret' => 'secreto',
            'broadcasting.connections.reverb.app_id' => 'uasnack',
        ]);
        app(BroadcastManager::class)->setDefaultDriver('reverb');
        require base_path('routes/channels.php');
    }

    public function test_el_alumno_duenio_puede_escuchar_su_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);

        $this->autorizar($pedido->codigo_pedido)->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_el_encargado_de_la_tienda_puede_escuchar_el_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);

        $this->actingAs($this->encargado);
        $this->autorizar($pedido->codigo_pedido, como: null)->assertOk();
    }

    // §13.2: nadie más escucha un pedido ajeno
    public function test_otro_alumno_no_puede_escuchar_el_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $otro = $this->crearUsuario('Carla', 'carla@info.uas.edu.mx', Rol::USUARIO);

        $this->actingAs($otro);
        $this->autorizar($pedido->codigo_pedido, como: null)->assertForbidden();
    }

    public function test_el_encargado_de_otra_tienda_no_puede_escuchar_el_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $otro = $this->crearUsuario('Dora', 'dora@info.uas.edu.mx', Rol::ENCARGADO_TIENDA);

        $this->actingAs($otro);
        $this->autorizar($pedido->codigo_pedido, como: null)->assertForbidden();
    }

    public function test_un_pedido_que_no_existe_no_se_autoriza(): void
    {
        $this->autorizar('TA-0000')->assertForbidden();
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-pedido.TA-0000',
        ])->assertUnauthorized();
    }

    // El evento sale cuando Stripe confirma el pago, por el canal del pedido y con su estado
    public function test_marcar_pagado_emite_el_cambio_de_estado(): void
    {
        Event::fake([PedidoCambioEstado::class]);
        $pedido = $this->crearPedido(EstadoPedido::PendientePago, EstadoPago::Pendiente);

        app(PedidoService::class)->marcarPagado($pedido);

        Event::assertDispatched(PedidoCambioEstado::class, function (PedidoCambioEstado $evento) use ($pedido) {
            return $evento->broadcastOn()[0]->name === "private-pedido.{$pedido->codigo_pedido}"
                && $evento->broadcastAs() === 'EstadoCambiado'
                && $evento->broadcastWith()['estado'] === 'PAGADO';
        });
    }

    // Un aviso repetido de Stripe no vuelve a emitir nada
    public function test_si_el_pedido_no_cambia_no_se_emite_nada(): void
    {
        Event::fake([PedidoCambioEstado::class]);
        $pedido = $this->crearPedido(EstadoPedido::Aceptado);

        app(PedidoService::class)->marcarPagado($pedido);

        Event::assertNotDispatched(PedidoCambioEstado::class);
    }

    private function autorizar(string $codigo, mixed $como = 'alumno')
    {
        if ($como === 'alumno') {
            $this->actingAs($this->alumno);
        }

        return $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-pedido.{$codigo}",
        ]);
    }
}
