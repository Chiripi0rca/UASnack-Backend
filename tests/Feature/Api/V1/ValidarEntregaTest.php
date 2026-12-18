<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Models\Pedido;
use App\Models\Tienda;
use App\Services\CodigoRetiroService;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #121 (HU-23): POST /tienda/entregas/validar.
class ValidarEntregaTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const URL = '/api/v1/tienda/entregas/validar';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
    }

    public function test_entrega_con_folio_y_pin(): void
    {
        $pedido = $this->pedidoListo();

        $this->actingAs($this->encargado)->postJson(self::URL, ['codigo_pedido' => $pedido->codigo_pedido, 'pin' => '0420'])
            ->assertOk()
            ->assertJsonPath('datos.codigo_pedido', $pedido->codigo_pedido)
            ->assertJsonPath('datos.estado', 'ENTREGADO')
            ->assertJsonMissingPath('datos.pin');
    }

    public function test_entrega_con_el_qr_del_alumno(): void
    {
        $pedido = $this->pedidoListo();
        $qr = app(CodigoRetiroService::class)->tokenQr($pedido)['token'];

        $this->actingAs($this->encargado)->postJson(self::URL, ['qr' => $qr])
            ->assertOk()
            ->assertJsonPath('datos.estado', 'ENTREGADO');
    }

    // CA-01: el código tiene que ser el de ese pedido
    public function test_un_pin_equivocado_avisa_cuantos_intentos_quedan(): void
    {
        $pedido = $this->pedidoListo();

        $this->actingAs($this->encargado)->postJson(self::URL, ['codigo_pedido' => $pedido->codigo_pedido, 'pin' => '1234'])
            ->assertStatus(422)
            ->assertJsonPath('error.codigo', 'PIN_INCORRECTO')
            ->assertJsonPath('error.mensaje', 'El PIN no coincide. Quedan 4 intentos.');
    }

    public function test_un_qr_alterado_no_entrega(): void
    {
        $pedido = $this->pedidoListo();
        $qr = app(CodigoRetiroService::class)->tokenQr($pedido)['token'];

        $this->actingAs($this->encargado)->postJson(self::URL, ['qr' => $qr.'x'])
            ->assertStatus(422)
            ->assertJsonPath('error.codigo', 'QR_INVALIDO');
        $this->assertSame(EstadoPedido::Listo, $pedido->fresh()->estado);
    }

    // CA-02: tras varios intentos fallidos el código se bloquea
    public function test_tras_cinco_fallos_responde_423(): void
    {
        $pedido = $this->pedidoListo();
        $pedido->forceFill(['intentos_pin' => Pedido::MAX_INTENTOS_PIN])->save();

        $this->actingAs($this->encargado)->postJson(self::URL, ['codigo_pedido' => $pedido->codigo_pedido, 'pin' => '0420'])
            ->assertStatus(423)
            ->assertJsonPath('error.codigo', 'PIN_BLOQUEADO');
    }

    // §13.1: un encargado no puede entregar el pedido de otra tienda, ni saber que existe
    public function test_el_pedido_de_otra_tienda_responde_404(): void
    {
        $pedido = $this->pedidoListo();
        $otro = $this->crearUsuario('Otro', 'otro@info.uas.edu.mx', 'encargado_tienda');
        Tienda::create(['nombre' => 'Otra', 'id_facultad' => $this->tienda->id_facultad, 'id_dueno' => $otro->id, 'cupo_bajo_demanda' => 1, 'umbral_espera_min' => 15]);

        $this->actingAs($otro)->postJson(self::URL, ['codigo_pedido' => $pedido->codigo_pedido, 'pin' => '0420'])
            ->assertNotFound();
        $this->assertSame(0, $pedido->fresh()->intentos_pin);
    }

    public function test_sin_datos_responde_422(): void
    {
        $this->actingAs($this->encargado)->postJson(self::URL, [])
            ->assertStatus(422);
        $this->actingAs($this->encargado)->postJson(self::URL, ['codigo_pedido' => 'TA-1', 'pin' => '12a4'])
            ->assertStatus(422);
    }

    public function test_un_alumno_no_puede_usarlo(): void
    {
        $this->actingAs($this->alumno)->postJson(self::URL, ['codigo_pedido' => 'TA-1', 'pin' => '1234'])
            ->assertForbidden();
    }

    private function pedidoListo(): Pedido
    {
        return app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion))->fresh();
    }
}
