<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\Pedido;
use App\Models\Tienda;
use App\Services\BitacoraActividad;
use App\Services\PedidoService;
use App\Services\ReputacionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #120 (HU-23): PedidoService::entregar y sus cinco validaciones (§6.2).
class EntregarPedidoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private PedidoService $pedidos;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->pedidos = app(PedidoService::class);
    }

    // CA-01: con el PIN correcto se entrega
    public function test_con_el_pin_correcto_se_entrega(): void
    {
        $pedido = $this->pedidoListo();

        $entregado = $this->pedidos->entregar($pedido, $this->tienda, '0420');

        $this->assertSame(EstadoPedido::Entregado, $entregado->fresh()->estado);
        $this->assertNotNull($entregado->fresh()->entregado_en);
        $this->assertSame(0, $entregado->fresh()->intentos_pin);
    }

    // con el QR ya validado no hace falta PIN
    public function test_con_el_qr_se_entrega_sin_pin(): void
    {
        $entregado = $this->pedidos->entregar($this->pedidoListo(), $this->tienda, null);

        $this->assertSame(EstadoPedido::Entregado, $entregado->fresh()->estado);
    }

    // CA-01: un PIN equivocado no entrega, suma un intento y queda en la bitácora
    public function test_un_pin_equivocado_suma_intento_y_se_anota(): void
    {
        $pedido = $this->pedidoListo();

        $this->esperarError('PIN_INCORRECTO', fn () => $this->pedidos->entregar($pedido, $this->tienda, '1111', $this->encargado->id), 'Quedan 4 intentos');

        $this->assertSame(EstadoPedido::Listo, $pedido->fresh()->estado);
        $this->assertSame(1, $pedido->fresh()->intentos_pin);
        $fallidos = app(BitacoraActividad::class)->de(BitacoraActividad::PIN_FALLIDO);
        $this->assertCount(1, $fallidos);
        $this->assertSame($this->encargado->id, $fallidos[0]['id_usuario']);
        $this->assertSame($pedido->codigo_pedido, $fallidos[0]['datos']['codigo_pedido']);
    }

    // CA-02: después de 5 intentos fallidos se bloquea, aunque luego llegue el PIN correcto
    public function test_cinco_fallos_bloquean_el_codigo(): void
    {
        $pedido = $this->pedidoListo();

        foreach (range(1, 5) as $_) {
            $this->esperarError('PIN_INCORRECTO', fn () => $this->pedidos->entregar($pedido, $this->tienda, '9999'));
        }

        $this->esperarError('PIN_BLOQUEADO', fn () => $this->pedidos->entregar($pedido, $this->tienda, '0420'));
        $this->assertSame(EstadoPedido::Listo, $pedido->fresh()->estado);
    }

    public function test_solo_si_esta_listo(): void
    {
        $this->esperarError('PEDIDO_NO_LISTO', fn () => $this->pedidos->entregar($this->crearPedido(EstadoPedido::EnPreparacion), $this->tienda, '0420'));

        $entregado = $this->pedidos->entregar($pedido = $this->pedidoListo(), $this->tienda, '0420');
        $this->esperarError('PEDIDO_NO_LISTO', fn () => $this->pedidos->entregar($pedido, $this->tienda, '0420'), 'ya se entregó');
    }

    public function test_vencida_la_ventana_no_se_entrega(): void
    {
        $pedido = $this->pedidoListo();
        $this->travel(16)->minutes();

        $this->esperarError('VENTANA_VENCIDA', fn () => $this->pedidos->entregar($pedido, $this->tienda, '0420'));
    }

    // §13.1: otra tienda no puede entregar un pedido que no es suyo
    public function test_otra_tienda_no_lo_puede_entregar(): void
    {
        $pedido = $this->pedidoListo();
        $otra = Tienda::create(['nombre' => 'Otra', 'id_facultad' => $this->tienda->id_facultad, 'cupo_bajo_demanda' => 1, 'umbral_espera_min' => 15]);

        $this->esperarError('PEDIDO_NO_ENCONTRADO', fn () => $this->pedidos->entregar($pedido, $otra, '0420'));
        $this->assertSame(0, $pedido->fresh()->intentos_pin);
    }

    // §8: recoger cuenta para quitar faltas
    public function test_entregar_cuenta_para_quitar_faltas(): void
    {
        app(ReputacionService::class)->registrarFalta($this->crearPedido(EstadoPedido::NoRecogido));

        $this->pedidos->entregar($this->pedidoListo(), $this->tienda, '0420');

        $this->assertSame(1, $this->alumno->fresh()->entregas_para_caducar);
    }

    private function pedidoListo(): Pedido
    {
        return $this->pedidos->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion))->fresh();
    }

    private function esperarError(string $codigo, callable $accion, ?string $mensaje = null): void
    {
        try {
            $accion();
            $this->fail("Se esperaba {$codigo}");
        } catch (ErrorNegocio $error) {
            $this->assertSame($codigo, $error->codigo);
            if ($mensaje) {
                $this->assertStringContainsString($mensaje, $error->getMessage());
            }
        }
    }
}
