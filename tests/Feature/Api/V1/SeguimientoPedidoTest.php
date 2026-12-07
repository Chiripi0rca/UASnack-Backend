<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Models\Rol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #79 (HU-12): GET /pedidos/{codigo}, el pedido para la pantalla de Seguimiento.
class SeguimientoPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_el_alumno_ve_su_pedido_con_estado_tienda_y_linea_de_tiempo(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Aceptado);
        $pedido->forceFill(['aceptado_en' => '2026-11-23 10:40:00'])->save();

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertOk()
            ->assertJsonPath('datos.codigo_pedido', $pedido->codigo_pedido)
            ->assertJsonPath('datos.estado', 'ACEPTADO')
            ->assertJsonPath('datos.total', '85.00')
            ->assertJsonPath('datos.fecha', '2026-11-23')
            ->assertJsonPath('datos.franja_inicio', '11:00')
            ->assertJsonPath('datos.franja_fin', '11:10')
            ->assertJsonPath('datos.tienda.nombre', 'Cafetería Central')
            ->assertJsonPath('datos.lineas.0.producto', 'Torta')
            ->assertJsonPath('datos.lineas.0.cantidad', 2)
            ->assertJsonPath('datos.puede_cancelar', false)
            ->assertJsonPath('datos.reembolsado', false)
            ->assertJsonPath('datos.linea_de_tiempo.listo_en', null)
            ->assertJsonMissingPath('datos.pin_retiro');

        $this->assertNotNull(
            $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
                ->json('datos.linea_de_tiempo.aceptado_en')
        );
    }

    public function test_antes_de_que_la_tienda_acepte_se_puede_cancelar(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertJsonPath('datos.puede_cancelar', true);
    }

    public function test_un_pedido_rechazado_trae_su_motivo_y_el_reembolso(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado, EstadoPago::Reembolsado);
        $pedido->forceFill(['motivo_rechazo' => 'sin_insumos'])->save();

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertJsonPath('datos.estado', 'RECHAZADO')
            ->assertJsonPath('datos.motivo_rechazo', 'sin_insumos')
            ->assertJsonPath('datos.reembolsado', true);
    }

    // §13.1: lo ajeno no existe
    public function test_el_pedido_de_otro_alumno_responde_404(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $otro = $this->crearUsuario('Carla', 'carla@info.uas.edu.mx', Rol::USUARIO);

        $this->actingAs($otro)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertNotFound()
            ->assertJsonPath('error.codigo', 'NO_ENCONTRADO');
    }

    public function test_un_folio_que_no_existe_responde_404(): void
    {
        $this->actingAs($this->alumno)->getJson('/api/v1/pedidos/TA-0000')->assertNotFound();
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->getJson('/api/v1/pedidos/TA-0000')->assertUnauthorized();
    }
}
