<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Models\Rol;
use App\Models\Tienda;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #110 (HU-21): canal privado tienda.{id}.pedidos para la Cola de pedidos del panel.
class CanalTiendaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();

        // Mismo arreglo que CanalPedidoTest: reverb con llaves falsas para poder firmar la suscripción
        config([
            'broadcasting.connections.reverb.key' => 'llave',
            'broadcasting.connections.reverb.secret' => 'secreto',
            'broadcasting.connections.reverb.app_id' => 'uasnack',
        ]);
        app(BroadcastManager::class)->setDefaultDriver('reverb');
        require base_path('routes/channels.php');
    }

    public function test_el_encargado_escucha_la_cola_de_su_tienda(): void
    {
        $this->actingAs($this->encargado)->autorizar($this->tienda->id)->assertOk()->assertJsonStructure(['auth']);
    }

    // §13.2: ni otro encargado ni un alumno escuchan la cola de una tienda ajena
    public function test_el_encargado_de_otra_tienda_no_la_escucha(): void
    {
        $otro = $this->crearUsuario('Dora', 'dora@info.uas.edu.mx', Rol::ENCARGADO_TIENDA);
        Tienda::create([
            'nombre' => 'Otra tienda',
            'id_facultad' => $this->tienda->id_facultad,
            'id_dueno' => $otro->id,
            'cupo_bajo_demanda' => 3,
            'umbral_espera_min' => 15,
        ]);

        $this->actingAs($otro)->autorizar($this->tienda->id)->assertForbidden();
    }

    public function test_un_alumno_no_la_escucha(): void
    {
        $this->actingAs($this->alumno)->autorizar($this->tienda->id)->assertForbidden();
    }

    // Cada cambio de estado llega también a la cola de la tienda
    public function test_el_cambio_de_estado_sale_por_el_canal_del_pedido_y_el_de_la_tienda(): void
    {
        $evento = new PedidoCambioEstado($this->crearPedido(EstadoPedido::Pagado));

        $canales = array_map(fn ($canal) => $canal->name, $evento->broadcastOn());

        $this->assertContains("private-tienda.{$this->tienda->id}.pedidos", $canales);
        $this->assertCount(2, $canales);
    }

    private function autorizar(int $idTienda)
    {
        return $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-tienda.{$idTienda}.pedidos",
        ]);
    }
}
