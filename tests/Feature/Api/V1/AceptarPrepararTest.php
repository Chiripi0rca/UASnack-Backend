<?php

namespace Tests\Feature\Api\V1;

use App\Enums\EstadoPedido;
use App\Events\PedidoCambioEstado;
use App\Exceptions\ErrorNegocio;
use App\Jobs\EnviarPushNotificacion;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\TestCase;

// #111 (HU-21): PedidoService::aceptar y preparar.
class AceptarPrepararTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Event::fake([PedidoCambioEstado::class]);
        $this->crearEscenario();
    }

    public function test_aceptar_pasa_de_pagado_a_aceptado_y_sella_la_hora(): void
    {
        $pedido = $this->servicio()->aceptar($this->crearPedido(EstadoPedido::Pagado));

        $this->assertSame(EstadoPedido::Aceptado, $pedido->fresh()->estado);
        $this->assertNotNull($pedido->fresh()->aceptado_en);
        Event::assertDispatched(PedidoCambioEstado::class, fn ($e) => $e->broadcastWith()['estado'] === 'ACEPTADO');
        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->plantilla === 'pedido_aceptado'
            && $job->datos['tienda'] === 'Cafetería Central');
    }

    public function test_preparar_pasa_de_aceptado_a_en_preparacion(): void
    {
        $pedido = $this->servicio()->preparar($this->crearPedido(EstadoPedido::Aceptado));

        $this->assertSame(EstadoPedido::EnPreparacion, $pedido->fresh()->estado);
        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->plantilla === 'pedido_en_preparacion');
    }

    // No se salta pasos ni se mueve un pedido que ya no está en la cola
    public function test_no_se_puede_preparar_un_pedido_sin_aceptar(): void
    {
        $this->assertRechaza(fn () => $this->servicio()->preparar($this->crearPedido(EstadoPedido::Pagado)));
    }

    public function test_no_se_puede_aceptar_dos_veces(): void
    {
        $pedido = $this->crearPedido(EstadoPedido::Pagado);
        $this->servicio()->aceptar($pedido);

        $this->assertRechaza(fn () => $this->servicio()->aceptar($pedido));
    }

    public function test_no_se_puede_aceptar_un_pedido_cancelado_ni_uno_sin_pagar(): void
    {
        $this->assertRechaza(fn () => $this->servicio()->aceptar($this->crearPedido(EstadoPedido::CanceladoPorUsuario)));
        $this->assertRechaza(fn () => $this->servicio()->aceptar($this->crearPedido(EstadoPedido::PendientePago)));
    }

    private function assertRechaza(callable $accion): void
    {
        try {
            $accion();
            $this->fail('Se esperaba ESTADO_NO_PERMITIDO');
        } catch (ErrorNegocio $error) {
            $this->assertSame('ESTADO_NO_PERMITIDO', $error->codigo);
            $this->assertSame(409, $error->status);
        }
    }

    private function servicio(): PedidoService
    {
        return app(PedidoService::class);
    }
}
