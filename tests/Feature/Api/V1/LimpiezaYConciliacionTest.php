<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Enums\EstadoProducto;
use App\Exceptions\ErrorNegocio;
use App\Models\Categorias;
use App\Models\Facultades;
use App\Models\OcupacionFranja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Tienda;
use App\Models\Usuario;
use App\Services\Stripe\CobrosStripe;
use Database\Seeders\JerarquiaInstitucionalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

// #180 (HU-11): pedidos:limpiar-pendientes y pagos:reconciliar.
// Stripe se simula con CobrosStripe: estas pruebas nunca llaman a la API real.
class LimpiezaYConciliacionTest extends TestCase
{
    use RefreshDatabase;

    private Usuario $alumno;

    private Tienda $tienda;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(JerarquiaInstitucionalSeeder::class);
        // devolverStock manda la copia a Mongo por la cola: aquí no hay Mongo
        Queue::fake();
        config(['uasnack.minutos_para_pagar' => 15, 'uasnack.minutos_antes_de_reconciliar' => 5]);

        $this->alumno = Usuario::create([
            'nombre' => 'Ana',
            'apellido' => 'López',
            'correo_institucional' => 'ana@info.uas.edu.mx',
            'id_facultad' => Facultades::firstOrFail()->id,
            'hash_password' => Hash::make('secreta123'),
            'telefono' => '6671234567',
        ]);
        $this->alumno->asignarRol(Rol::USUARIO);

        $this->tienda = Tienda::create([
            'nombre' => 'Cafetería',
            'id_facultad' => $this->alumno->id_facultad,
            'cupo_bajo_demanda' => 3,
            'umbral_espera_min' => 15,
        ]);
        $this->tienda->id_cuenta_stripe = 'acct_123';
        $this->tienda->save();

        // Se pidieron 2 y quedó en 0: el pedido lo agotó
        $this->producto = Producto::create([
            'id_tienda' => $this->tienda->id,
            'id_categoria' => Categorias::firstOrCreate(['nombre' => 'Comida rápida'])->id,
            'nombre' => 'Torta',
            'precio' => 42.50,
            'stock_hoy' => 0,
            'tiempo_prep_min' => 6,
            'tiempo_prep_max' => 8,
            'estado_producto' => EstadoProducto::Agotado->value,
        ]);
    }

    // --- pedidos:limpiar-pendientes ---

    public function test_un_pedido_sin_pagar_se_cancela_y_devuelve_stock_y_cocina(): void
    {
        [$pedido, $pago] = $this->pedidoSinPagar(hace: 20);
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldReceive('consultarIntento')->andReturn($this->intento('requires_payment_method')),
            $m->shouldReceive('cancelarIntento')->once()->with('pi_1', 'acct_123')->andReturn(true),
        ]);

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $pedido->refresh();
        $this->assertSame(EstadoPedido::CanceladoSinPago, $pedido->estado);
        $this->assertNotNull($pedido->cancelado_en);
        $this->assertSame(EstadoPago::Fallido, $pago->fresh()->estado);
        // Las 2 tortas regresan y el producto vuelve a estar disponible
        $this->assertSame(2, $this->producto->fresh()->stock_hoy);
        $this->assertSame(EstadoProducto::Disponible->value, $this->producto->fresh()->estado_producto);
        // Los 12 minutos de cocina que apartó se liberan
        $this->assertSame(0, OcupacionFranja::first()->minutos_ocupados);
    }

    public function test_un_pedido_reciente_no_se_toca(): void
    {
        [$pedido] = $this->pedidoSinPagar(hace: 5);
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldNotReceive('consultarIntento'),
            $m->shouldNotReceive('cancelarIntento'),
        ]);

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $this->assertSame(EstadoPedido::PendientePago, $pedido->fresh()->estado);
    }

    // El alumno sí pagó pero el aviso de Stripe se perdió: no se cancela, se da por pagado
    public function test_si_stripe_dice_que_ya_se_cobro_el_pedido_se_paga_en_vez_de_cancelarse(): void
    {
        [$pedido, $pago] = $this->pedidoSinPagar(hace: 20);
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldReceive('consultarIntento')->andReturn($this->intento('succeeded', 8500, 'ch_1')),
            $m->shouldNotReceive('cancelarIntento'),
        ]);

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $this->assertSame(EstadoPedido::Pagado, $pedido->fresh()->estado);
        $this->assertSame(EstadoPago::Pagado, $pago->fresh()->estado);
        $this->assertSame(0, $this->producto->fresh()->stock_hoy);
    }

    // Stripe se está cobrando en ese momento: se espera al siguiente minuto
    public function test_si_el_cobro_esta_en_proceso_no_se_cancela(): void
    {
        [$pedido] = $this->pedidoSinPagar(hace: 20);
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldReceive('consultarIntento')->andReturn($this->intento('processing')),
            $m->shouldNotReceive('cancelarIntento'),
        ]);

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $this->assertSame(EstadoPedido::PendientePago, $pedido->fresh()->estado);
    }

    // Se cobró justo entre la consulta y la cancelación: Stripe ya no deja cancelar
    public function test_si_stripe_ya_no_deja_cancelar_el_pedido_no_se_cancela(): void
    {
        [$pedido] = $this->pedidoSinPagar(hace: 20);
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldReceive('consultarIntento')->andReturn($this->intento('requires_payment_method')),
            $m->shouldReceive('cancelarIntento')->andReturn(false),
        ]);

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $this->assertSame(EstadoPedido::PendientePago, $pedido->fresh()->estado);
        $this->assertSame(0, $this->producto->fresh()->stock_hoy);
    }

    // Si Stripe no responde, ese pedido se reintenta el siguiente minuto y el comando no truena
    public function test_si_stripe_no_responde_el_pedido_se_queda_para_el_siguiente_minuto(): void
    {
        [$pedido] = $this->pedidoSinPagar(hace: 20);
        $this->simularStripe(fn (MockInterface $m) => $m->shouldReceive('consultarIntento')
            ->andThrow(new ErrorNegocio('STRIPE_NO_DISPONIBLE', 'No pudimos conectar con el servicio de pagos.', 502)));

        $this->artisan('pedidos:limpiar-pendientes')->assertSuccessful();

        $this->assertSame(EstadoPedido::PendientePago, $pedido->fresh()->estado);
    }

    // --- pagos:reconciliar ---

    public function test_reconciliar_paga_el_pedido_cuyo_aviso_se_perdio(): void
    {
        [$pedido, $pago] = $this->pedidoSinPagar(hace: 10);
        $this->simularStripe(fn (MockInterface $m) => $m->shouldReceive('consultarIntento')
            ->once()->with('pi_1', 'acct_123')
            ->andReturn($this->intento('succeeded', 8500, 'ch_1')));

        $this->artisan('pagos:reconciliar')->assertSuccessful();

        $this->assertSame(EstadoPedido::Pagado, $pedido->fresh()->estado);
        $this->assertSame(EstadoPago::Pagado, $pago->fresh()->estado);
        $this->assertSame('ch_1', $pago->fresh()->id_charge);
    }

    public function test_reconciliar_marca_fallido_un_cobro_cancelado_en_stripe(): void
    {
        [$pedido, $pago] = $this->pedidoSinPagar(hace: 10);
        $this->simularStripe(fn (MockInterface $m) => $m->shouldReceive('consultarIntento')
            ->andReturn($this->intento('canceled')));

        $this->artisan('pagos:reconciliar')->assertSuccessful();

        $this->assertSame(EstadoPago::Fallido, $pago->fresh()->estado);
        $this->assertSame(EstadoPedido::PendientePago, $pedido->fresh()->estado);
    }

    // Recién creado: todavía se espera el aviso normal de Stripe
    public function test_reconciliar_no_pregunta_por_pagos_recientes(): void
    {
        $this->pedidoSinPagar(hace: 2);
        $this->simularStripe(fn (MockInterface $m) => $m->shouldNotReceive('consultarIntento'));

        $this->artisan('pagos:reconciliar')->assertSuccessful();
    }

    // Un pedido que se cobró pero ya no se va a entregar: #73 devuelve ese dinero
    public function test_reconciliar_devuelve_los_cobros_por_devolver(): void
    {
        [$pedido, $pago] = $this->pedidoSinPagar(hace: 30);
        $pedido->forceFill(['estado' => EstadoPedido::CanceladoSinPago])->save();
        $pago->forceFill(['estado' => EstadoPago::Pagado])->save();
        $this->simularStripe(fn (MockInterface $m) => [
            $m->shouldNotReceive('consultarIntento'),
            $m->shouldReceive('reembolsar')->once()->andReturn(['id' => 're_1', 'status' => 'succeeded']),
        ]);

        $this->artisan('pagos:reconciliar')
            ->expectsOutputToContain('devueltos: 1')
            ->assertSuccessful();

        $this->assertSame(EstadoPago::Reembolsado, $pago->fresh()->estado);
    }

    // --- Ayudas ---

    // Pedido de 2 tortas ($85.00, 12 min de cocina a las 11:00) creado hace $hace minutos, con su pago pendiente
    private function pedidoSinPagar(int $hace): array
    {
        $creado = now()->subMinutes($hace);
        OcupacionFranja::create([
            'id_tienda' => $this->tienda->id,
            'franja_inicio' => '2026-11-23 11:00:00',
            'minutos_ocupados' => 12,
        ]);

        $pedido = Pedido::create([
            'codigo_pedido' => 'TA-'.Str::upper(Str::random(6)),
            'clave_idempotencia' => (string) Str::uuid(),
            'id_usuario' => $this->alumno->id,
            'id_tienda' => $this->tienda->id,
            'estado' => EstadoPedido::PendientePago,
            'modo_retiro' => Pedido::RETIRO_FRANJA,
            'total' => '85.00',
            'minutos_cocina' => 12,
            'reparto_cocina' => [['franja_inicio' => '2026-11-23 11:00:00', 'minutos' => 12]],
            'pin_retiro' => '0420',
        ]);
        $pedido->forceFill(['creado_en' => $creado])->save();
        $pedido->detalle()->create([
            'id_producto' => $this->producto->id,
            'cantidad' => 2,
            'precio_unitario' => 42.50,
            'descuento_aplicado' => 0,
            'subtotal' => 85,
        ]);

        $pago = Pago::create([
            'id_pedido' => $pedido->id,
            'id_payment_intent' => 'pi_1',
            'monto' => '85.00',
            'comision_plataforma' => '0.00',
            'estado' => EstadoPago::Pendiente,
        ]);
        $pago->forceFill(['creado_en' => $creado])->save();

        return [$pedido, $pago];
    }

    private function intento(string $estado, int $cobrado = 0, ?string $cargo = null): array
    {
        return ['id' => 'pi_1', 'status' => $estado, 'amount_received' => $cobrado, 'latest_charge' => $cargo];
    }

    private function simularStripe(callable $comoResponde): void
    {
        $this->mock(CobrosStripe::class, $comoResponde);
    }
}
