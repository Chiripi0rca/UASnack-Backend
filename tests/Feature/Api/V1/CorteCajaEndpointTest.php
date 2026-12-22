<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Models\Tienda;
use App\Services\CorteCajaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #124 (HU-27): GET /tienda/corte.
class CorteCajaEndpointTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const URL = '/api/v1/tienda/corte';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->travelTo('2026-12-03 18:00:00'); // 11:00 en Mazatlán
    }

    // CA-01: hoy se calcula al momento, con la bitácora de pagos
    public function test_el_dia_de_hoy_se_calcula_en_vivo(): void
    {
        $entregado = $this->crearPedido(EstadoPedido::Entregado);
        $entregado->forceFill(['entregado_en' => now()])->save();
        $this->crearPedido(EstadoPedido::NoRecogido)->forceFill(['vence_en' => now()])->save();
        $devuelto = $this->crearPedido(EstadoPedido::CanceladoPorUsuario, EstadoPago::Reembolsado);
        $devuelto->pagos()->update(['reembolsado_en' => now()]);

        $this->actingAs($this->encargado)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.fecha', '2026-12-03')
            ->assertJsonPath('datos.cerrado', false)
            ->assertJsonPath('datos.total_vendido', '255.00')
            ->assertJsonPath('datos.pedidos_entregados', 1)
            ->assertJsonPath('datos.pedidos_no_recogidos', 1)
            ->assertJsonPath('datos.monto_reembolsado', '85.00')
            ->assertJsonPath('datos.total_neto', '170.00')
            ->assertJsonCount(3, 'datos.pagos')
            ->assertJsonPath('datos.pagos.0.codigo_pedido', $devuelto->codigo_pedido)
            ->assertJsonPath('datos.pagos.0.estado', 'reembolsado');
    }

    // CA-02: un día ya cerrado regresa lo que guardó la tarea nocturna
    public function test_un_dia_cerrado_regresa_el_corte_guardado(): void
    {
        $this->crearPedido(EstadoPedido::Entregado)->forceFill(['entregado_en' => now()])->save();
        app(CorteCajaService::class)->consolidar($this->tienda->id, '2026-12-03');

        $this->travelTo('2026-12-04 18:00:00');
        $this->actingAs($this->encargado)->getJson(self::URL.'?fecha=2026-12-03')
            ->assertOk()
            ->assertJsonPath('datos.cerrado', true)
            ->assertJsonPath('datos.cerrado_en', fn ($v) => $v !== null)
            ->assertJsonPath('datos.pedidos_entregados', 1)
            ->assertJsonPath('datos.total_vendido', '85.00');
    }

    // CA-03: solo el corte de mi tienda
    public function test_no_ve_las_ventas_de_otra_tienda(): void
    {
        $otro = $this->crearUsuario('Otro', 'otro@info.uas.edu.mx', 'encargado_tienda');
        $otra = Tienda::create(['nombre' => 'Otra', 'id_facultad' => $this->tienda->id_facultad, 'id_dueno' => $otro->id, 'cupo_bajo_demanda' => 1, 'umbral_espera_min' => 15]);
        $this->crearPedido(EstadoPedido::Entregado)->forceFill(['entregado_en' => now()])->save();
        app(CorteCajaService::class)->consolidarDia('2026-12-03');

        $this->actingAs($otro)->getJson(self::URL.'?fecha=2026-12-03')
            ->assertOk()
            ->assertJsonPath('datos.total_vendido', '0.00')
            ->assertJsonPath('datos.pedidos_entregados', 0)
            ->assertJsonCount(0, 'datos.pagos');
    }

    public function test_no_acepta_fechas_futuras_ni_mal_escritas(): void
    {
        $this->actingAs($this->encargado)->getJson(self::URL.'?fecha=2026-12-04')
            ->assertStatus(422)
            ->assertJsonPath('error.campos.fecha.0', 'No hay corte de un día que no ha pasado.');
        $this->actingAs($this->encargado)->getJson(self::URL.'?fecha=03-12-2026')
            ->assertStatus(422);
    }

    public function test_ni_el_alumno_ni_el_admin_lo_ven(): void
    {
        $this->actingAs($this->alumno)->getJson(self::URL)->assertForbidden();
        $admin = $this->crearUsuario('Admin', 'admin@info.uas.edu.mx', 'administrador');
        $this->actingAs($admin)->getJson(self::URL)->assertForbidden();
    }
}
