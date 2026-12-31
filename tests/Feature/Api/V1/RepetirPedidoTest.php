<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Enums\EstadoProducto;
use App\Models\OpcionProducto;
use App\Models\Pedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #129 (HU-18): GET /pedidos/ultimo/repetir.
class RepetirPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const URL = '/api/v1/pedidos/ultimo/repetir';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    // CA-01: arma el carrito con el último pedido, sin crear otro
    public function test_regresa_las_lineas_del_ultimo_pedido(): void
    {
        $this->crearPedido(EstadoPedido::Entregado);
        $ultimo = $this->crearPedido(EstadoPedido::Entregado);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.codigo_pedido', $ultimo->codigo_pedido)
            ->assertJsonPath('datos.tienda.id', $this->tienda->id)
            ->assertJsonPath('datos.lineas.0.producto', 'Torta')
            ->assertJsonPath('datos.lineas.0.cantidad', 2)
            ->assertJsonPath('datos.lineas.0.disponible', true)
            ->assertJsonPath('datos.total', '85.00')
            ->assertJsonPath('datos.todo_disponible', true);

        $this->assertSame(2, Pedido::withoutGlobalScopes()->count());
    }

    // CA-02: con el precio de hoy, no con el que pagó
    public function test_usa_el_precio_actual(): void
    {
        $this->crearPedido(EstadoPedido::Entregado);
        $this->producto->update(['precio' => 50]);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.lineas.0.precio_unitario', 50)
            ->assertJsonPath('datos.total', '100.00');
    }

    // CA-03: lo agotado se marca y no suma
    public function test_avisa_lo_agotado(): void
    {
        $this->crearPedido(EstadoPedido::Entregado);
        $this->producto->update(['estado_producto' => EstadoProducto::Agotado->value]);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.lineas.0.disponible', false)
            ->assertJsonPath('datos.lineas.0.aviso', 'Hoy está agotado.')
            ->assertJsonPath('datos.total', '0.00')
            ->assertJsonPath('datos.todo_disponible', false);
    }

    // CA-03: si queda menos stock, se ajusta la cantidad y se avisa
    public function test_ajusta_la_cantidad_al_stock(): void
    {
        $this->crearPedido(EstadoPedido::Entregado);
        $this->producto->update(['stock_hoy' => 1]);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.lineas.0.cantidad', 1)
            ->assertJsonPath('datos.lineas.0.disponible', true)
            ->assertJsonPath('datos.lineas.0.aviso', 'Solo quedan 1.')
            ->assertJsonPath('datos.total', '42.50')
            ->assertJsonPath('datos.todo_disponible', false);
    }

    // Los extras que siguen se conservan y cobran; los que ya no existen se quitan avisando
    public function test_conserva_extras_vigentes_y_quita_los_borrados(): void
    {
        $queso = $this->producto->opciones()->create(['tipo' => OpcionProducto::EXTRA, 'nombre' => 'Queso', 'precio' => 8]);
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $pedido->detalle()->first()->update(['extras' => [
            ['id' => (string) $queso->id, 'nombre' => 'Queso', 'precio' => 8],
            ['id' => '999', 'nombre' => 'Aguacate', 'precio' => 10],
        ]]);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.lineas.0.extras.0.nombre', 'Queso')
            ->assertJsonPath('datos.lineas.0.extras', fn ($e) => count($e) === 1)
            ->assertJsonPath('datos.lineas.0.aviso', 'Ya no se ofrece "Aguacate".')
            ->assertJsonPath('datos.total', '101.00');
    }

    // Los pedidos que no se pagaron no cuentan
    public function test_ignora_los_no_pagados_y_sin_pedidos_da_404(): void
    {
        $this->crearPedido(EstadoPedido::PendientePago, null);
        $this->crearPedido(EstadoPedido::CanceladoSinPago, null);

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertNotFound()
            ->assertJsonPath('error.codigo', 'SIN_PEDIDOS');
    }

    // Con id_tienda solo busca en esa tienda; y nunca regresa pedidos de otro alumno
    public function test_filtra_por_tienda_y_por_alumno(): void
    {
        $this->crearPedido(EstadoPedido::Entregado);
        $otro = $this->crearUsuario('Caro', 'caro@info.uas.edu.mx', 'usuario');

        $this->actingAs($this->alumno)->getJson(self::URL.'?id_tienda='.($this->tienda->id + 50))->assertNotFound();
        $this->actingAs($otro)->getJson(self::URL)->assertNotFound();
        $this->actingAs($this->alumno)->getJson(self::URL.'?id_tienda='.$this->tienda->id)->assertOk();
    }

    // Si la tienda dejó de recibir pedidos, todo sale no disponible
    public function test_tienda_inactiva(): void
    {
        $this->crearPedido(EstadoPedido::Entregado, EstadoPago::Pagado);
        $this->tienda->forceFill(['activa' => false])->save();

        $this->actingAs($this->alumno)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.tienda.activa', false)
            ->assertJsonPath('datos.lineas.0.disponible', false)
            ->assertJsonPath('datos.todo_disponible', false);
    }
}
