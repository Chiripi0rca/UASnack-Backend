<?php

namespace Tests\Feature\Api\V1;

use App\Models\Descuento;
use App\Models\Tienda;
use App\Services\CapacidadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #138 (HU-20): GET/PUT /tienda/descuentos.
class DescuentosTiendaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const URL = '/api/v1/tienda/descuentos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->travelTo(Carbon::parse('2026-11-23 08:00', CapacidadService::ZONA_HORARIA)); // lunes
    }

    public function test_crea_y_lista_los_descuentos(): void
    {
        $this->actingAs($this->encargado)->putJson(self::URL, ['descuentos' => [
            $this->datos(['porcentaje' => 10]),
            $this->datos(['porcentaje' => 20, 'id_categoria' => $this->producto->id_categoria, 'dias_semana' => [6]]),
        ]])
            ->assertOk()
            ->assertJsonCount(2, 'datos')
            ->assertJsonPath('datos.0.porcentaje', 10)
            ->assertJsonPath('datos.0.dias_semana', [1, 2, 3, 4, 5])
            ->assertJsonPath('datos.0.vigente_hoy', true)
            ->assertJsonPath('datos.1.categoria', 'Comida rápida')
            ->assertJsonPath('datos.1.vigente_hoy', false); // solo sábados

        $this->actingAs($this->encargado)->getJson(self::URL)->assertOk()->assertJsonCount(2, 'datos');
    }

    // PUT es la lista completa: con id actualiza, sin id crea, lo que falta se borra
    public function test_actualiza_crea_y_borra(): void
    {
        $a = $this->crear(10);
        $b = $this->crear(15);

        $this->actingAs($this->encargado)->putJson(self::URL, ['descuentos' => [
            $this->datos(['id' => $a->id, 'porcentaje' => 30, 'activo' => false]),
            $this->datos(['porcentaje' => 5]),
        ]])->assertOk()->assertJsonCount(2, 'datos');

        $this->assertSame(30, $a->fresh()->porcentaje);
        $this->assertSame('inactivo', $a->fresh()->activo);
        $this->assertNull($b->fresh());
        $this->assertSame(2, Descuento::count());
    }

    public function test_valida_horas_fechas_y_porcentaje(): void
    {
        $this->actingAs($this->encargado)->putJson(self::URL, ['descuentos' => [
            $this->datos(['hora_inicio' => '12:00', 'hora_fin' => '11:00', 'vigente_hasta' => '2026-10-01', 'porcentaje' => 95]),
        ]])
            ->assertStatus(422)
            ->assertJsonPath('error.campos', fn ($c) => isset($c['descuentos.0.hora_fin'], $c['descuentos.0.vigente_hasta'], $c['descuentos.0.porcentaje']));
    }

    // §13.1: ni el producto ni los descuentos de otra tienda
    public function test_no_toca_lo_de_otra_tienda(): void
    {
        $otro = $this->crearUsuario('Otro', 'otro@info.uas.edu.mx', 'encargado_tienda');
        $otra = Tienda::create(['nombre' => 'Otra', 'id_facultad' => $this->tienda->id_facultad, 'id_dueno' => $otro->id, 'cupo_bajo_demanda' => 1, 'umbral_espera_min' => 15]);
        $ajeno = $this->crear(10);

        // el otro encargado no lo ve…
        $this->actingAs($otro)->getJson(self::URL)->assertOk()->assertJsonCount(0, 'datos');
        // …ni lo puede editar por id
        $this->actingAs($otro)->putJson(self::URL, ['descuentos' => [$this->datos(['id' => $ajeno->id])]])->assertNotFound();
        // …ni rebajar un producto que no es suyo
        $this->actingAs($otro)->putJson(self::URL, ['descuentos' => [$this->datos(['id_producto' => $this->producto->id])]])
            ->assertStatus(422)
            ->assertJsonPath('error.campos', fn ($c) => ($c['descuentos.0.id_producto'][0] ?? null) === 'Ese producto no es de tu tienda.');
        // y guardar su lista vacía no borra lo de la otra tienda
        $this->actingAs($otro)->putJson(self::URL, ['descuentos' => []])->assertOk();
        $this->assertNotNull($ajeno->fresh());
        $this->assertSame(0, Descuento::where('id_tienda', $otra->id)->count());
    }

    public function test_dias_repetidos_en_un_descuento(): void
    {
        $this->actingAs($this->encargado)->putJson(self::URL, ['descuentos' => [$this->datos(['dias_semana' => [1, 1]])]])
            ->assertStatus(422)
            ->assertJsonPath('error.campos', fn ($c) => ($c['descuentos.0.dias_semana'][0] ?? null) === 'Un día está repetido.');
    }

    public function test_el_alumno_no_entra(): void
    {
        $this->actingAs($this->alumno)->getJson(self::URL)->assertForbidden();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'porcentaje' => 10,
            'hora_inicio' => '11:00',
            'hora_fin' => '12:00',
            'dias_semana' => [1, 2, 3, 4, 5],
            'id_categoria' => null,
            'id_producto' => null,
            'vigente_desde' => '2026-11-01',
            'vigente_hasta' => null,
            'activo' => true,
        ];
    }

    private function crear(int $porcentaje): Descuento
    {
        return Descuento::create([
            'id_tienda' => $this->tienda->id, 'porcentaje' => $porcentaje, 'hora_inicio' => '11:00', 'hora_fin' => '12:00',
            'dias_semana' => json_encode([1]), 'vigente_desde' => '2026-11-01', 'activo' => 'activo',
        ]);
    }
}
