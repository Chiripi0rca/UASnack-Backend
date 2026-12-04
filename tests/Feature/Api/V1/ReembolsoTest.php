<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Services\PagoService;
use App\Services\Stripe\CobrosStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #73 (HU-10): reembolso automático por Stripe a la misma tarjeta.
// Stripe se simula con CobrosStripe: estas pruebas nunca llaman a la API real.
class ReembolsoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private const SECRETO = 'whsec_prueba';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.stripe.webhook_secret' => self::SECRETO]);
        $this->crearEscenario();
    }

    // CA: sin intervención de nadie, a la misma tarjeta (el mismo cobro), y queda en el historial
    public function test_devuelve_el_cobro_y_el_pago_queda_reembolsado(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->with("pi_{$pedido->id}", 'acct_123', "uasnack-pedido-{$pedido->id}-reembolso", null, true)
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->assertTrue(app(PagoService::class)->reembolsar($pedido));

        $pago = $pedido->pagos()->first();
        $this->assertSame(EstadoPago::Reembolsado, $pago->estado);
        $this->assertSame('re_1', $pago->id_reembolso);
        $this->assertNotNull($pago->reembolsado_en);

        // CA: el alumno lo ve en su historial de pagos (GET /pagos)
        $this->actingAs($this->alumno)->getJson('/api/v1/pagos')
            ->assertOk()
            ->assertJsonPath('datos.0.codigo_pedido', $pedido->codigo_pedido)
            ->assertJsonPath('datos.0.estado', 'reembolsado');
    }

    // Con UASNACK_COMISION_PCT=0 el cobro no lleva comisión y Stripe rechaza el reembolso si se pide
    // devolverla ("has no application fee to refund"): en ese caso no se pide.
    public function test_sin_comision_no_pide_devolver_la_comision(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);
        $pedido->pagos()->update(['comision_plataforma' => 0]);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->withArgs(fn ($pi, $cuenta, $clave, $motivo, $conComision) => $conComision === false)
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->assertTrue(app(PagoService::class)->reembolsar($pedido));
    }

    public function test_el_motivo_del_alumno_se_manda_a_stripe(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::CanceladoPorUsuario);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->withArgs(fn ($pi, $cuenta, $clave, $motivo) => $motivo === 'requested_by_customer')
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->assertTrue(app(PagoService::class)->reembolsar($pedido, 'requested_by_customer'));
    }

    // Pedirlo dos veces no devuelve dos veces
    public function test_un_reembolso_ya_pedido_no_se_pide_otra_vez(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->andReturn(['id' => 're_1', 'status' => 'pending']));

        $servicio = app(PagoService::class);
        $this->assertTrue($servicio->reembolsar($pedido));
        $this->assertTrue($servicio->reembolsar($pedido));

        // Pendiente en Stripe: sigue "pagado" hasta que llegue el aviso
        $this->assertSame(EstadoPago::Pagado, $pedido->pagos()->first()->estado);
    }

    public function test_sin_cobro_hecho_no_hay_nada_que_devolver(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::CanceladoSinPago, EstadoPago::Fallido);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldNotReceive('reembolsar'));

        $this->assertFalse(app(PagoService::class)->reembolsar($pedido));
    }

    public function test_si_stripe_rechaza_el_reembolso_el_pago_no_cambia(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->andReturn(['id' => 're_1', 'status' => 'failed']));

        $this->assertFalse(app(PagoService::class)->reembolsar($pedido));

        $pago = $pedido->pagos()->first();
        $this->assertSame(EstadoPago::Pagado, $pago->estado);
        $this->assertNull($pago->id_reembolso);
    }

    // El aviso de Stripe termina un reembolso que quedó pendiente
    public function test_el_aviso_charge_refunded_marca_el_pago_reembolsado(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);

        $this->avisar('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => "pi_{$pedido->id}"])
            ->assertOk();

        $this->assertSame(EstadoPago::Reembolsado, $pedido->pagos()->first()->estado);
    }

    public function test_el_aviso_refund_updated_solo_cuenta_si_ya_se_devolvio(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);

        $this->avisar('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'pending', 'payment_intent' => "pi_{$pedido->id}"]);
        $this->assertSame(EstadoPago::Pagado, $pedido->pagos()->first()->estado);

        $this->avisar('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'payment_intent' => "pi_{$pedido->id}"]);
        $this->assertSame(EstadoPago::Reembolsado, $pedido->pagos()->first()->estado);
    }

    // Si Stripe estaba caído al cancelar, pagos:reconciliar lo devuelve después, sin que nadie haga nada
    public function test_reconciliar_devuelve_los_cobros_pendientes_de_reembolso(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::CanceladoPorUsuario);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->once()
            ->andReturn(['id' => 're_1', 'status' => 'succeeded']));

        $this->artisan('pagos:reconciliar')
            ->expectsOutputToContain('devueltos: 1')
            ->assertSuccessful();

        $this->assertSame(EstadoPago::Reembolsado, $pedido->pagos()->first()->estado);
    }

    public function test_si_stripe_sigue_caido_reconciliar_lo_deja_en_el_log_y_no_truena(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Rechazado);
        $this->mock(CobrosStripe::class, fn (MockInterface $m) => $m->shouldReceive('reembolsar')
            ->andThrow(new ErrorNegocio('STRIPE_NO_DISPONIBLE', 'Sin conexión.', 502)));

        $this->artisan('pagos:reconciliar')
            ->expectsOutputToContain("pedido {$pedido->codigo_pedido} en RECHAZADO")
            ->assertSuccessful();

        $this->assertSame(EstadoPago::Pagado, $pedido->pagos()->first()->estado);
    }

    private function avisar(string $tipo, array $objeto)
    {
        $cuerpo = json_encode([
            'id' => 'evt_'.uniqid(),
            'object' => 'event',
            'type' => $tipo,
            'account' => 'acct_123',
            'data' => ['object' => $objeto],
        ]);
        $t = time();
        $firma = "t={$t},v1=".hash_hmac('sha256', "{$t}.{$cuerpo}", self::SECRETO);

        return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $firma,
            'CONTENT_TYPE' => 'application/json',
        ], $cuerpo);
    }
}
