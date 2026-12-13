<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\IncidenciaNoshow;
use App\Services\ReputacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #117 (HU-17): ReputacionService::registrarFalta / caducarFaltas y GET /reputacion.
class ReputacionTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private ReputacionService $reputacion;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->reputacion = app(ReputacionService::class);
        $this->travelTo('2026-10-14 12:00:00');
    }

    // La escalera de §8: advertencia, ventana reducida, bloqueo de 7 días, bloqueo del semestre
    public function test_cada_falta_sube_un_escalon(): void
    {
        $faltas = collect(range(1, 4))->map(fn () => $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido)));

        $this->assertSame(
            [IncidenciaNoshow::ADVERTENCIA, IncidenciaNoshow::VENTANA_REDUCIDA, IncidenciaNoshow::BLOQUEO_TEMPORAL, IncidenciaNoshow::BLOQUEO_PERIODO],
            $faltas->pluck('penalizacion_aplicada')->all(),
        );
        $this->assertNull($faltas[0]->bloqueado_hasta);
        $this->assertSame('2026-10-21', $faltas[2]->bloqueado_hasta->format('Y-m-d'));
        // el resto del semestre: hasta el 31 de diciembre
        $this->assertSame('2026-12-31', $faltas[3]->bloqueado_hasta->setTimezone('America/Mazatlan')->format('Y-m-d'));
    }

    public function test_un_pedido_es_una_sola_falta(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::NoRecogido);

        $this->reputacion->registrarFalta($pedido);
        $this->reputacion->registrarFalta($pedido);

        $this->assertSame(1, IncidenciaNoshow::count());
    }

    // CA-02: se quita una falta por cada 10 pedidos recogidos
    public function test_diez_pedidos_recogidos_quitan_una_falta(): void
    {
        $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));
        $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));

        foreach (range(1, 9) as $_) {
            $this->reputacion->caducarFaltas($this->alumno);
        }
        $this->assertCount(2, $this->reputacion->faltasActivas($this->alumno));

        $this->reputacion->caducarFaltas($this->alumno);
        $activas = $this->reputacion->faltasActivas($this->alumno);
        $this->assertCount(1, $activas);
        // se quitó la más vieja
        $this->assertSame(IncidenciaNoshow::VENTANA_REDUCIDA, $activas->first()->penalizacion_aplicada);
    }

    public function test_sin_faltas_recoger_no_acumula(): void
    {
        $this->reputacion->caducarFaltas($this->alumno);

        $this->assertSame(0, $this->alumno->fresh()->entregas_para_caducar);
    }

    // §8: las faltas se reinician cada semestre
    public function test_en_el_semestre_siguiente_ya_no_cuentan(): void
    {
        $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));

        $this->travelTo('2027-01-10 12:00:00');

        $this->assertCount(0, $this->reputacion->faltasActivas($this->alumno));
    }

    // CA-01 y CA-03: cuántas faltas, qué pedido las originó y si está bloqueado y hasta cuándo
    public function test_el_alumno_ve_sus_faltas_y_su_bloqueo(): void
    {
        $pedidos = collect(range(1, 3))->map(fn () => $this->crearPedido(EstadoPedido::NoRecogido));
        $pedidos->each(fn ($p) => $this->reputacion->registrarFalta($p));

        $this->actingAs($this->alumno)->getJson('/api/v1/reputacion')
            ->assertOk()
            ->assertJsonPath('datos.faltas', 3)
            ->assertJsonPath('datos.nivel', 'bloqueado')
            ->assertJsonPath('datos.bloqueado_hasta', fn ($hasta) => str_starts_with($hasta, '2026-10-21'))
            ->assertJsonPath('datos.pedidos_para_quitar_falta', 10)
            ->assertJsonPath('datos.incidencias.0.codigo_pedido', $pedidos[2]->codigo_pedido)
            ->assertJsonPath('datos.incidencias.0.tienda', 'Cafetería Central');

        // y el perfil trae el número de faltas
        $this->actingAs($this->alumno)->getJson('/api/v1/auth/yo')
            ->assertJsonPath('usuario.faltas', 3);
    }

    public function test_sin_faltas_esta_en_verde(): void
    {
        $this->crearPedido(EstadoPedido::Entregado)->forceFill(['entregado_en' => now()])->save();

        $this->actingAs($this->alumno)->getJson('/api/v1/reputacion')
            ->assertOk()
            ->assertJsonPath('datos.faltas', 0)
            ->assertJsonPath('datos.nivel', 'sin_faltas')
            ->assertJsonPath('datos.pedidos_cumplidos', 1)
            ->assertJsonPath('datos.bloqueado_hasta', null)
            ->assertJsonPath('datos.incidencias', []);
    }

    // otro alumno no ve las faltas ajenas: cada quien ve solo las suyas
    public function test_solo_ve_las_suyas(): void
    {
        $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));
        $otro = $this->crearUsuario('Carlos', 'carlos@info.uas.edu.mx', 'usuario');

        $this->actingAs($otro)->getJson('/api/v1/reputacion')
            ->assertJsonPath('datos.faltas', 0);
    }
}
