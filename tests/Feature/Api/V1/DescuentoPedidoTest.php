<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoDescuento;
use App\Models\Descuento;
use App\Models\Producto;
use App\Services\CapacidadService;
use App\Services\CatalogoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #137 (HU-20): el descuento de la franja se aplica al total en el servidor (§7.6).
class DescuentoPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private CatalogoService $catalogo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->catalogo = app(CatalogoService::class);
        $this->travelTo(Carbon::parse('2026-11-23 08:00', CapacidadService::ZONA_HORARIA)); // lunes
    }

    // CA-02: si la franja tiene descuento vigente, se aplica solo al total
    public function test_aplica_el_descuento_de_la_franja(): void
    {
        $this->descuento(10, '11:00', '12:00');

        $calculo = $this->catalogo->calcularTotal($this->dosTortas(), $this->franja('11:00'));

        $this->assertEquals(76.50, $calculo['total']);
        $this->assertEquals(38.25, $calculo['lineas'][0]['precio_unitario']); // ya con descuento
        $this->assertEquals(8.50, $calculo['lineas'][0]['descuento_aplicado']); // lo rebajado en la línea
        $this->assertSame(10, $calculo['lineas'][0]['porcentaje_descuento']);
    }

    // §7.6: nunca se acumulan, se aplica el mayor
    public function test_con_dos_descuentos_se_aplica_el_mayor(): void
    {
        $this->descuento(10, '11:00', '12:00');
        $this->descuento(25, '11:00', '11:30', ['id_categoria' => $this->producto->id_categoria]);

        // 25% de $42.50 = $10.625 → $10.63; $31.87 × 2
        $this->assertEquals(63.74, $this->catalogo->calcularTotal($this->dosTortas(), $this->franja('11:00'))['total']);
    }

    public function test_el_descuento_de_otro_producto_no_aplica(): void
    {
        $otro = Producto::create([
            'id_tienda' => $this->tienda->id, 'id_categoria' => $this->producto->id_categoria, 'nombre' => 'Agua',
            'precio' => 15, 'stock_hoy' => 5, 'tiempo_prep_min' => 0, 'tiempo_prep_max' => 0, 'estado_producto' => 'disponible',
        ]);
        $this->descuento(50, '11:00', '12:00', ['id_producto' => $otro->id]);

        $this->assertEquals(85.00, $this->catalogo->calcularTotal($this->dosTortas(), $this->franja('11:00'))['total']);
    }

    // CA-03: solo descuentos activos y dentro de su vigencia (y de ese día y esa hora)
    public function test_no_aplica_inactivos_vencidos_de_otro_dia_ni_fuera_de_hora(): void
    {
        $this->descuento(10, '11:00', '12:00', ['activo' => EstadoDescuento::Inactivo->value]);
        $this->descuento(15, '11:00', '12:00', ['vigente_hasta' => '2026-11-22']);
        $this->descuento(20, '11:00', '12:00', ['dias_semana' => json_encode([2, 3])]);
        $this->descuento(30, '11:00', '12:00', ['vigente_desde' => '2026-11-24']);
        $this->descuento(40, '12:00', '13:00');

        $this->assertEquals(85.00, $this->catalogo->calcularTotal($this->dosTortas(), $this->franja('11:00'))['total']);
    }

    // "voy saliendo" no tiene franja: no lleva descuento de franja valle
    public function test_voy_saliendo_no_lleva_descuento(): void
    {
        $this->descuento(10, '00:00', '23:59');

        $this->assertEquals(85.00, $this->catalogo->calcularTotal($this->dosTortas(), null)['total']);
    }

    // redondeo al centavo: 33% de $42.50 = $14.025 → $14.03
    public function test_redondea_al_centavo(): void
    {
        $this->descuento(33, '11:00', '12:00');

        $linea = $this->catalogo->calcularTotal([['id_producto' => $this->producto->id, 'cantidad' => 1]], $this->franja('11:00'))['lineas'][0];
        $this->assertEquals(28.47, $linea['precio_unitario']);
        $this->assertEquals(14.03, $linea['descuento_aplicado']);
    }

    private function dosTortas(): array
    {
        return [['id_producto' => $this->producto->id, 'cantidad' => 2]];
    }

    private function franja(string $hora): Carbon
    {
        return Carbon::parse("2026-11-23 {$hora}", CapacidadService::ZONA_HORARIA);
    }

    private function descuento(int $porcentaje, string $desde, string $hasta, array $extra = []): Descuento
    {
        return Descuento::create($extra + [
            'id_tienda' => $this->tienda->id,
            'porcentaje' => $porcentaje,
            'hora_inicio' => $desde,
            'hora_fin' => $hasta,
            'dias_semana' => json_encode([1, 2, 3, 4, 5]),
            'vigente_desde' => '2026-11-01',
            'vigente_hasta' => null,
            'activo' => EstadoDescuento::Activo->value,
        ]);
    }
}
