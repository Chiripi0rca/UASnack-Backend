<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\Calificacion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #133 (HU-19): tabla calificaciones y la relación Pedido::calificacion.
class CalificacionModeloTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
    }

    public function test_guarda_la_calificacion_del_pedido(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);

        $this->calificar($pedido, 4, 'Muy rica');

        $this->assertSame(4, $pedido->fresh()->calificacion->estrellas);
        $this->assertSame('Muy rica', $pedido->fresh()->calificacion->comentario);
        $this->assertNotNull($pedido->fresh()->calificacion->creado_en);
    }

    // CA-03: un pedido se califica una sola vez, también en la base
    public function test_un_pedido_no_se_califica_dos_veces(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $this->calificar($pedido, 5);

        $this->expectException(QueryException::class);
        $this->calificar($pedido, 1);
    }

    public function test_sin_calificar_la_relacion_es_null(): void
    {
        $this->assertNull($this->crearPedido(EstadoPedido::Entregado)->calificacion);
    }

    private function calificar($pedido, int $estrellas, ?string $comentario = null): Calificacion
    {
        return Calificacion::create([
            'id_pedido' => $pedido->id, 'id_usuario' => $pedido->id_usuario, 'id_tienda' => $pedido->id_tienda,
            'estrellas' => $estrellas, 'comentario' => $comentario,
        ]);
    }
}
