<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Services\CodigoRetiroService;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #86 (HU-14): PIN de 4 dígitos y token firmado del QR.
class CodigoRetiroTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private CodigoRetiroService $codigos;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->crearEscenario();
        $this->codigos = app(CodigoRetiroService::class);
    }

    public function test_el_pin_siempre_trae_cuatro_digitos(): void
    {
        foreach (range(1, 50) as $_) {
            $this->assertMatchesRegularExpression('/^\d{4}$/', $this->codigos->nuevoPin());
        }
    }

    // Al pasar a LISTO arranca la ventana: vence_en = listo_en + 15 min
    public function test_marcar_listo_sella_hasta_cuando_se_guarda(): void
    {
        $this->travelTo(now()->setTime(11, 5, 0));

        $pedido = app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion));

        $this->assertSame('11:20', $pedido->fresh()->vence_en->format('H:i'));
        $this->assertTrue($pedido->fresh()->dentroDeVentana());

        $this->travel(15)->minutes();
        $this->assertFalse($pedido->fresh()->dentroDeVentana());
    }

    // CA-01: el QR trae el folio de ESE pedido, firmado; no trae el PIN
    public function test_el_qr_lleva_el_folio_firmado_y_no_el_pin(): void
    {
        $pedido = $this->pedidoListo();

        $qr = $this->codigos->tokenQr($pedido);

        $this->assertStringNotContainsString($pedido->pin_retiro, explode('.', $qr['token'])[0]);
        $this->assertSame($pedido->codigo_pedido, $this->codigos->folioDelQr($qr['token']));
    }

    public function test_un_qr_alterado_no_sirve(): void
    {
        $pedido = $this->pedidoListo();
        $token = $this->codigos->tokenQr($pedido)['token'];

        // otro folio con la firma del primero
        $alterado = 'TA-0000'.substr($token, strlen($pedido->codigo_pedido));

        $this->assertErrorNegocio('QR_INVALIDO', fn () => $this->codigos->folioDelQr($alterado));
        $this->assertErrorNegocio('QR_INVALIDO', fn () => $this->codigos->folioDelQr('cualquier cosa'));
    }

    // Vigencia corta: una foto del QR deja de servir a los pocos minutos
    public function test_el_qr_vence_a_los_cinco_minutos(): void
    {
        $token = $this->codigos->tokenQr($this->pedidoListo())['token'];

        $this->travel(CodigoRetiroService::MINUTOS_TOKEN)->minutes();
        $this->travel(1)->seconds();

        $this->assertErrorNegocio('QR_VENCIDO', fn () => $this->codigos->folioDelQr($token));
    }

    // CA-02: nunca vale más allá de la ventana del pedido
    public function test_el_qr_no_dura_mas_que_la_ventana(): void
    {
        $pedido = $this->pedidoListo();
        $pedido->vence_en = now()->addMinutes(2);

        $qr = $this->codigos->tokenQr($pedido);

        $this->assertEquals($pedido->vence_en->getTimestamp(), $qr['expira_en']->getTimestamp());
    }

    private function pedidoListo()
    {
        return app(PedidoService::class)->marcarListo($this->crearPedido(EstadoPedido::EnPreparacion))->fresh();
    }

    private function assertErrorNegocio(string $codigo, callable $accion): void
    {
        try {
            $accion();
            $this->fail("Se esperaba el error {$codigo}");
        } catch (ErrorNegocio $error) {
            $this->assertSame($codigo, $error->codigo);
        }
    }
}
