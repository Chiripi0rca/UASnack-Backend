<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Models\CorteCaja;
use App\Models\Pedido;
use App\Models\Tienda;
use App\Services\CorteCajaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #123 (HU-27): CorteCajaService y el comando nocturno cortes:consolidar.
class CorteCajaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        // 3 de diciembre, 11:00 en Mazatlán (UTC-7)
        $this->travelTo('2026-12-03 18:00:00');
    }

    // CA-01: total vendido, entregados y no recogidos del día
    public function test_suma_ventas_entregas_no_recogidos_y_reembolsos(): void
    {
        $this->escenarioDelDia();

        $cifras = app(CorteCajaService::class)->calcular($this->tienda->id, '2026-12-03');

        $this->assertSame([
            'total_vendido' => '255.00',     // entregado + no recogido + el que luego se devolvió
            'pedidos_entregados' => 1,
            'pedidos_no_recogidos' => 1,
            'monto_reembolsado' => '85.00',
        ], $cifras);
    }

    // CA-02: el comando de la medianoche cierra el día anterior solo
    public function test_el_comando_cierra_el_dia_anterior(): void
    {
        $this->escenarioDelDia();

        $this->travelTo('2026-12-04 07:05:00'); // 00:05 del 4 en Mazatlán
        $this->artisan('cortes:consolidar')->assertSuccessful();

        $corte = CorteCaja::where('id_tienda', $this->tienda->id)->sole();
        $this->assertSame('2026-12-03', $corte->fecha->toDateString());
        $this->assertSame('255.00', $corte->total_vendido);
        $this->assertSame(1, $corte->pedidos_entregados);
        $this->assertNotNull($corte->cerrado_en);
    }

    // El día es el de Mazatlán: las 23:30 del 3 (06:30 UTC del 4) cuentan para el 3
    public function test_respeta_la_medianoche_de_mazatlan(): void
    {
        $this->travelTo('2026-12-04 06:30:00');
        $this->entregado();
        $this->travelTo('2026-12-04 07:30:00');
        $this->entregado();

        $servicio = app(CorteCajaService::class);
        $this->assertSame(1, $servicio->calcular($this->tienda->id, '2026-12-03')['pedidos_entregados']);
        $this->assertSame(1, $servicio->calcular($this->tienda->id, '2026-12-04')['pedidos_entregados']);
    }

    // Correrlo dos veces actualiza el corte, no lo duplica
    public function test_es_idempotente(): void
    {
        $this->entregado();
        $this->artisan('cortes:consolidar', ['fecha' => '2026-12-03'])->assertSuccessful();
        $this->entregado();
        $this->artisan('cortes:consolidar', ['fecha' => '2026-12-03'])->assertSuccessful();

        $corte = CorteCaja::where('id_tienda', $this->tienda->id)->sole();
        $this->assertSame(2, $corte->pedidos_entregados);
        $this->assertSame('170.00', $corte->total_vendido);
    }

    // Cada tienda tiene su corte; las ventas de una no se cuelan en la otra
    public function test_cada_tienda_tiene_su_corte(): void
    {
        $otra = Tienda::create(['nombre' => 'Otra', 'id_facultad' => $this->tienda->id_facultad, 'cupo_bajo_demanda' => 1, 'umbral_espera_min' => 15]);
        $this->entregado();
        $this->crearPedido(EstadoPedido::Entregado, EstadoPago::Pagado, $otra)->forceFill(['entregado_en' => now()])->save();
        $this->crearPedido(EstadoPedido::Entregado, EstadoPago::Pagado, $otra)->forceFill(['entregado_en' => now()])->save();

        $this->artisan('cortes:consolidar', ['fecha' => '2026-12-03'])->assertSuccessful();

        $this->assertSame(1, CorteCaja::where('id_tienda', $this->tienda->id)->value('pedidos_entregados'));
        $this->assertSame(2, CorteCaja::where('id_tienda', $otra->id)->value('pedidos_entregados'));
    }

    public function test_una_fecha_mal_escrita_no_corre(): void
    {
        $this->artisan('cortes:consolidar', ['fecha' => '03/12/2026'])->assertFailed();
        $this->assertSame(0, CorteCaja::count());
    }

    // entregado, no recogido, uno devuelto y uno sin pagar (que no cuenta)
    private function escenarioDelDia(): void
    {
        $this->entregado();
        $this->crearPedido(EstadoPedido::NoRecogido)->forceFill(['vence_en' => now()])->save();

        $devuelto = $this->crearPedido(EstadoPedido::CanceladoPorUsuario, EstadoPago::Reembolsado);
        $devuelto->pagos()->update(['reembolsado_en' => now()]);

        $this->crearPedido(EstadoPedido::CanceladoSinPago, EstadoPago::Pendiente);
    }

    private function entregado(): Pedido
    {
        $pedido = $this->crearPedido(EstadoPedido::Entregado);
        $pedido->forceFill(['entregado_en' => now()])->save();

        return $pedido;
    }
}
