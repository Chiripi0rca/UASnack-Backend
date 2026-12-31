<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\CapacidadFranja;
use App\Models\DemandaFranja;
use App\Services\BitacoraActividad;
use App\Services\CapacidadService;
use App\Services\DemandaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #143 (HU-29): demanda_por_franja, agregación nocturna y sugerencia de cupo.
class DemandaFranjaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const LUNES = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->tienda->forceFill(['duracion_franja_min' => 10])->save();
        $this->travelTo('2026-12-08 12:00:00'); // martes; "ayer" en Mazatlán es el lunes 7
    }

    // §7.5: cada vez que alguien se topa con una franja llena se anota en la bitácora
    public function test_la_franja_llena_se_registra(): void
    {
        $this->actingAs($this->alumno)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pedidos', [
                'id_tienda' => $this->tienda->id,
                'modo_retiro' => 'franja',
                'franja' => ['fecha' => '2026-12-08', 'inicio' => '03:00'],
                'lineas' => [['id_producto' => $this->producto->id, 'cantidad' => 2]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'FRANJA_LLENA');

        $registro = app(BitacoraActividad::class)->de(BitacoraActividad::FRANJA_LLENA)->first();
        $this->assertSame($this->tienda->id, $registro['id_tienda']);
        $this->assertSame('2026-12-08 03:00', $registro['datos']['franja']);
        $this->assertSame(12, $registro['datos']['minutos']);
    }

    // T-90: promedio por día de la semana de lo atendido y lo rechazado, últimas 4 semanas
    public function test_agrega_la_demanda_de_cuatro_semanas(): void
    {
        $this->pedidoEn('2026-11-10 11:00:00', 6); // martes: abre la historia (4 semanas)
        foreach (['2026-11-16', '2026-11-23', '2026-11-30', '2026-12-07'] as $lunes) {
            $this->pedidoEn("$lunes 11:00:00", 12);
        }
        $this->pedidoEn('2026-11-30 11:00:00', 12, EstadoPedido::Rechazado); // no ocupó cocina
        app(BitacoraActividad::class)->registrar(BitacoraActividad::FRANJA_LLENA, $this->alumno->id, $this->tienda->id, ['franja' => '2026-11-30 11:00', 'minutos' => 6]);

        $this->artisan('demanda:agregar')->assertSuccessful();

        $lunes = DemandaFranja::where('dia_semana', self::LUNES)->get()->keyBy(fn ($d) => substr($d->franja, 0, 5));
        $this->assertSame(1.0, $lunes['11:00']->pedidos_promedio);
        $this->assertSame(12.0, $lunes['10:50']->minutos_cocina_promedio);
        $this->assertSame(1.5, $lunes['10:50']->minutos_rechazados_promedio);
        $this->assertSame(4, $lunes['10:50']->semanas);

        // repetirlo no duplica
        $this->artisan('demanda:agregar')->assertSuccessful();
        $this->assertSame(1, DemandaFranja::where('dia_semana', self::LUNES)->where('franja', '10:50:00')->count());
    }

    // Arranque en frío: con menos de 4 semanas no se sugiere nada
    public function test_sin_historial_no_sugiere(): void
    {
        $this->pedidoEn('2026-12-07 11:00:00', 12);
        app(DemandaService::class)->agregar($this->tienda);

        $sugerencia = app(CapacidadService::class)->sugerirCupo($this->tienda->fresh(), self::LUNES);

        $this->assertSame('SIN_HISTORIAL', $sugerencia['tipo']);
        $this->assertSame([], $sugerencia['cambios']);
    }

    // T-91: si el total del día alcanza, se mueve gente de la valle a la pico
    public function test_redistribuye_sin_subir_el_total(): void
    {
        $this->capacidad(['10:00' => 2, '11:00' => 1]);
        $this->demanda(['10:00' => 0.5, '11:00' => 18]);

        $s = app(CapacidadService::class)->sugerirCupo($this->tienda->fresh(), self::LUNES);

        $this->assertSame('REDISTRIBUIR', $s['tipo']);
        $this->assertSame(3, $s['total_actual']);
        $this->assertSame(3, $s['total_sugerido']);
        $this->assertSame([
            ['dia_semana' => 1, 'hora_inicio' => '10:00', 'personas_actuales' => 2, 'personas_sugeridas' => 1],
            ['dia_semana' => 1, 'hora_inicio' => '11:00', 'personas_actuales' => 1, 'personas_sugeridas' => 2],
        ], $s['cambios']);
        $this->assertStringContainsString('Tu hora pico es 11:00', $s['mensaje']);
        $this->assertStringContainsString('A las 10:00 casi no vendes', $s['mensaje']);
    }

    // T-91: si no alcanza, se amplía; nunca más allá del techo (lo más que pone en una franja)
    public function test_amplia_sin_pasar_el_techo(): void
    {
        $this->capacidad(['10:00' => 2, '11:00' => 1]);
        $this->demanda(['10:00' => 18, '11:00' => 40]);

        $s = app(CapacidadService::class)->sugerirCupo($this->tienda->fresh(), self::LUNES);

        $this->assertSame('AMPLIAR', $s['tipo']);
        $this->assertSame([['dia_semana' => 1, 'hora_inicio' => '11:00', 'personas_actuales' => 1, 'personas_sugeridas' => 2]], $s['cambios']);
        $this->assertSame(4, $s['total_sugerido']);
    }

    // Si alcanza, no propone nada; y nunca toca capacidad_franjas
    public function test_sin_cambios_y_no_modifica_la_capacidad(): void
    {
        $this->capacidad(['10:00' => 2, '11:00' => 2]);
        $this->demanda(['10:00' => 10, '11:00' => 15]);

        $s = app(CapacidadService::class)->sugerirCupo($this->tienda->fresh(), self::LUNES);

        $this->assertSame('SIN_CAMBIOS', $s['tipo']);
        $this->assertSame([20, 20], CapacidadFranja::orderBy('hora_inicio')->pluck('minutos_cocina')->map(fn ($m) => (int) $m)->all());
    }

    private function pedidoEn(string $franja, int $minutos, EstadoPedido $estado = EstadoPedido::Entregado): void
    {
        $cocina = \Illuminate\Support\Carbon::parse($franja)->subMinutes(10)->format('Y-m-d H:i:s');
        $this->crearPedido($estado)->update([
            'franja_inicio' => $franja,
            'reparto_cocina' => [['franja_inicio' => $cocina, 'minutos' => $minutos]],
        ]);
    }

    private function capacidad(array $personas): void
    {
        foreach ($personas as $hora => $p) {
            CapacidadFranja::create([
                'id_tienda' => $this->tienda->id, 'dia_semana' => self::LUNES,
                'hora_inicio' => "$hora:00", 'hora_fin' => date('H:i:s', strtotime("$hora +10 minutes")), 'minutos_cocina' => $p * 10,
            ]);
        }
    }

    private function demanda(array $minutos): void
    {
        foreach ($minutos as $hora => $m) {
            DemandaFranja::create([
                'id_tienda' => $this->tienda->id, 'dia_semana' => self::LUNES, 'franja' => "$hora:00",
                'pedidos_promedio' => 1, 'minutos_cocina_promedio' => $m, 'minutos_rechazados_promedio' => 0,
                'semanas' => 4, 'actualizado_en' => now(),
            ]);
        }
    }
}
