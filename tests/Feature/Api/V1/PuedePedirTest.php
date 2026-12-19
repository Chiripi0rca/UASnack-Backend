<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\IncidenciaNoshow;
use App\Models\ReglasFacultad;
use App\Services\PedidoService;
use App\Services\ReputacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #126 (HU-32): ReputacionService::puedePedir y la escalera de la facultad.
class PuedePedirTest extends TestCase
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

    // CA-01: con la falta de bloqueo no puede pedir hasta que pase el bloqueo
    public function test_bloqueado_no_puede_crear_pedidos(): void
    {
        $this->faltas(3);
        $this->assertFalse($this->reputacion->puedePedir($this->alumno));

        $this->actingAs($this->alumno)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pedidos', [
                'id_tienda' => $this->tienda->id,
                'modo_retiro' => 'voy_saliendo',
                'lineas' => [['id_producto' => $this->producto->id, 'cantidad' => 1]],
            ])
            ->assertForbidden()
            ->assertJsonPath('error.codigo', 'USUARIO_BLOQUEADO')
            ->assertJsonPath('error.mensaje', 'Por faltas acumuladas no puedes pedir hasta el 21/10/2026.');

        $this->travelTo('2026-10-21 13:00:00');
        $this->assertTrue($this->reputacion->puedePedir($this->alumno));
    }

    public function test_con_advertencia_si_puede_pedir(): void
    {
        $this->faltas(1);

        $this->assertTrue($this->reputacion->puedePedir($this->alumno));
    }

    // §8: con 2 faltas la ventana de los pedidos siguientes baja a 10 minutos
    public function test_con_dos_faltas_la_ventana_es_reducida(): void
    {
        $this->assertSame(15, $this->reputacion->minutosParaRecoger($this->alumno));

        $this->faltas(2);
        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->assertSame(10, $this->reputacion->minutosParaRecoger($this->alumno));
        $this->assertSame('12:10', $pedido->fresh()->vence_en->format('H:i'));
    }

    // La escalera sale de las reglas de la facultad del alumno
    public function test_la_escalera_es_la_de_su_facultad(): void
    {
        $this->reglas(['faltas_bloqueo' => 2, 'dias_bloqueo' => 3, 'faltas_bloqueo_periodo' => 5]);

        $faltas = $this->faltas(2);

        $this->assertSame(IncidenciaNoshow::BLOQUEO_TEMPORAL, $faltas[1]->penalizacion_aplicada);
        $this->assertSame('2026-10-17', $faltas[1]->bloqueado_hasta->format('Y-m-d'));
    }

    // CA-02: cambiar las reglas no toca las faltas ya registradas
    public function test_un_cambio_de_reglas_no_es_retroactivo(): void
    {
        $vieja = $this->faltas(1)[0];
        $this->assertSame(IncidenciaNoshow::ADVERTENCIA, $vieja->penalizacion_aplicada);

        // ahora una sola falta bloquea
        $this->reglas(['faltas_ventana_reducida' => 1, 'faltas_bloqueo' => 1, 'faltas_bloqueo_periodo' => 9]);

        $this->assertSame(IncidenciaNoshow::ADVERTENCIA, $vieja->fresh()->penalizacion_aplicada);
        $this->assertTrue($this->reputacion->puedePedir($this->alumno));

        // la siguiente falta sí usa la regla nueva
        $nueva = $this->faltas(1)[0];
        $this->assertSame(IncidenciaNoshow::BLOQUEO_TEMPORAL, $nueva->penalizacion_aplicada);
    }

    private function faltas(int $cuantas)
    {
        return collect(range(1, $cuantas))
            ->map(fn () => $this->reputacion->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido)));
    }

    private function reglas(array $cambios): void
    {
        $reglas = ReglasFacultad::deFacultad($this->alumno->id_facultad);
        $reglas->fill($cambios)->save();
    }
}
