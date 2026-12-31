<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\Calificacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #134 (HU-19): POST /pedidos/{codigo}/calificar.
class CalificarPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    // CA-01: de 1 a 5 estrellas y un comentario opcional
    public function test_califica_un_pedido_entregado(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => 5, 'comentario' => '  Llegó calientita  '])
            ->assertCreated()
            ->assertJsonPath('datos.estrellas', 5)
            ->assertJsonPath('datos.comentario', 'Llegó calientita');

        $calificacion = Calificacion::sole();
        $this->assertSame($this->tienda->id, $calificacion->id_tienda);
        $this->assertSame($this->alumno->id, $calificacion->id_usuario);
    }

    public function test_el_comentario_es_opcional(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => 3])
            ->assertCreated()
            ->assertJsonPath('datos.comentario', null);
    }

    // CA-03: solo una vez
    public function test_no_se_califica_dos_veces(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => 4])->assertCreated();

        $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => 1])
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'YA_CALIFICADO');
        $this->assertSame(4, Calificacion::sole()->estrellas);
    }

    public function test_solo_despues_de_recogerlo(): void
    {
        foreach ([EstadoPedido::Listo, EstadoPedido::NoRecogido, EstadoPedido::CanceladoPorUsuario] as $estado) {
            $this->actingAs($this->alumno)->postJson($this->url($this->crearPedido($estado)), ['estrellas' => 5])
                ->assertStatus(409)
                ->assertJsonPath('error.codigo', 'PEDIDO_NO_ENTREGADO');
        }
        $this->assertSame(0, Calificacion::count());
    }

    public function test_estrellas_fuera_de_rango(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        foreach ([0, 6, 'cinco', null] as $estrellas) {
            $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => $estrellas])
                ->assertStatus(422)
                ->assertJsonPath('error.campos.estrellas.0', 'Elige de 1 a 5 estrellas.');
        }
    }

    public function test_un_pedido_ajeno_responde_404(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $otro = $this->crearUsuario('Otro', 'otro@info.uas.edu.mx', 'usuario');

        $this->actingAs($otro)->postJson($this->url($pedido), ['estrellas' => 5])->assertNotFound();
    }

    // CA-02: el Seguimiento dice si falta calificar; omitirlo no bloquea nada
    public function test_el_seguimiento_dice_si_puede_calificar(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertJsonPath('datos.puede_calificar', true)
            ->assertJsonPath('datos.calificacion', null);

        $this->actingAs($this->alumno)->postJson($this->url($pedido), ['estrellas' => 2])->assertCreated();

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$pedido->codigo_pedido}")
            ->assertJsonPath('datos.puede_calificar', false)
            ->assertJsonPath('datos.calificacion.estrellas', 2);

        $this->actingAs($this->alumno)->getJson("/api/v1/pedidos/{$this->crearPedido(EstadoPedido::Listo)->codigo_pedido}")
            ->assertJsonPath('datos.puede_calificar', false);
    }

    private function url($pedido): string
    {
        return "/api/v1/pedidos/{$pedido->codigo_pedido}/calificar";
    }
}
