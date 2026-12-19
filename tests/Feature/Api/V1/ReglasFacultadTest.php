<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\IncidenciaNoshow;
use App\Models\ReglasFacultad;
use App\Services\ReputacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #127 (HU-32): GET/PUT /admin/reglas.
class ReglasFacultadTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const URL = '/api/v1/admin/reglas';

    private const REGLAS = [
        'ventana_recogida_min' => 20,
        'ventana_reducida_min' => 12,
        'faltas_ventana_reducida' => 2,
        'faltas_bloqueo' => 4,
        'dias_bloqueo' => 5,
        'faltas_bloqueo_periodo' => 6,
        'pedidos_para_caducar' => 8,
        'horario_apertura' => '08:00',
        'horario_cierre' => '18:30',
        'duracion_franja_min' => 15,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->admin = $this->crearUsuario('Admin', 'admin@info.uas.edu.mx', 'administrador');
    }

    private $admin;

    // Sin guardar nunca, regresa los valores de §8
    public function test_sin_reglas_guardadas_regresa_las_de_siempre(): void
    {
        $this->actingAs($this->admin)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('datos.ventana_recogida_min', 15)
            ->assertJsonPath('datos.ventana_reducida_min', 10)
            ->assertJsonPath('datos.faltas_bloqueo', 3)
            ->assertJsonPath('datos.dias_bloqueo', 7)
            ->assertJsonPath('datos.horario_apertura', '07:00')
            ->assertJsonPath('datos.actualizado_en', null);
    }

    // CA-01: el administrador define la escalera
    public function test_el_administrador_guarda_las_reglas(): void
    {
        $this->actingAs($this->admin)->putJson(self::URL, self::REGLAS)
            ->assertOk()
            ->assertJsonPath('datos.faltas_bloqueo', 4)
            ->assertJsonPath('datos.horario_cierre', '18:30')
            ->assertJsonPath('datos.actualizado_en', fn ($v) => $v !== null);

        $this->actingAs($this->admin)->getJson(self::URL)->assertJsonPath('datos.ventana_recogida_min', 20);

        // y aplican a los alumnos de la facultad
        $this->assertSame(20, app(ReputacionService::class)->minutosParaRecoger($this->alumno));
        $this->assertSame(1, ReglasFacultad::count());
    }

    // CA-02: hacia adelante, nunca retroactivo
    public function test_las_faltas_viejas_conservan_su_consecuencia(): void
    {
        $vieja = app(ReputacionService::class)->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));

        $this->actingAs($this->admin)->putJson(self::URL, ['faltas_ventana_reducida' => 1, 'faltas_bloqueo' => 2, 'faltas_bloqueo_periodo' => 3] + self::REGLAS)
            ->assertOk();

        $this->assertSame(IncidenciaNoshow::ADVERTENCIA, $vieja->fresh()->penalizacion_aplicada);
    }

    public function test_la_escalera_tiene_que_subir(): void
    {
        $this->actingAs($this->admin)->putJson(self::URL, ['faltas_bloqueo' => 2] + self::REGLAS)
            ->assertStatus(422)
            ->assertJsonPath('error.campos.faltas_bloqueo.0', fn ($m) => $m !== null);

        $this->actingAs($this->admin)->putJson(self::URL, ['ventana_reducida_min' => 30] + self::REGLAS)
            ->assertStatus(422)
            ->assertJsonPath('error.campos.ventana_reducida_min.0', fn ($m) => $m !== null);

        $this->actingAs($this->admin)->putJson(self::URL, ['horario_cierre' => '07:00'] + self::REGLAS)
            ->assertStatus(422)
            ->assertJsonPath('error.campos.horario_cierre.0', fn ($m) => $m !== null);
    }

    // CA-03: solo el administrador
    public function test_ni_el_encargado_ni_el_alumno_pueden(): void
    {
        foreach ([$this->encargado, $this->alumno] as $usuario) {
            $this->actingAs($usuario)->getJson(self::URL)->assertForbidden();
            $this->actingAs($usuario)->putJson(self::URL, self::REGLAS)->assertForbidden();
        }
        $this->assertSame(0, ReglasFacultad::count());
    }

    // T-77: una tienda nueva toma la duración de franja de la facultad
    public function test_una_tienda_nueva_usa_las_reglas(): void
    {
        $this->actingAs($this->admin)->putJson(self::URL, self::REGLAS)->assertOk();

        $this->actingAs($this->admin)->postJson('/api/v1/admin/tiendas', [
            'nombre' => 'Nueva', 'ubicacion' => 'Edificio B', 'horario_apertura' => '08:00', 'horario_cierre' => '18:00',
        ])->assertCreated();

        $this->assertSame(15, (int) \App\Models\Tienda::where('nombre', 'Nueva')->value('duracion_franja_min'));
    }
}
