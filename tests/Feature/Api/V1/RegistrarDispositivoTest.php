<?php

namespace Tests\Feature\Api\V1;

use App\Services\Notificaciones\AlmacenNotificaciones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PedidosDePrueba;
use Tests\Fakes\AlmacenNotificacionesEnMemoria;
use Tests\TestCase;

// #84 (HU-13): POST /auth/dispositivos guarda el token de FCM del alumno.
class RegistrarDispositivoTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private AlmacenNotificacionesEnMemoria $almacen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->almacen = new AlmacenNotificacionesEnMemoria();
        $this->instance(AlmacenNotificaciones::class, $this->almacen);
    }

    public function test_guarda_el_token_del_dispositivo_y_responde_204(): void
    {
        $this->actingAs($this->alumno)
            ->postJson('/api/v1/auth/dispositivos', ['token' => 'token-fcm-123', 'plataforma' => 'android'])
            ->assertNoContent();

        $this->assertSame(['token-fcm-123'], $this->almacen->tokensDe($this->alumno->id));
        $this->assertSame('android', $this->almacen->tokens['token-fcm-123']['plataforma']);
    }

    // El teléfono cambió de cuenta: el token pasa a la cuenta nueva, no se queda en las dos
    public function test_el_mismo_token_con_otra_cuenta_se_mueve_a_la_nueva(): void
    {
        $this->actingAs($this->alumno)
            ->postJson('/api/v1/auth/dispositivos', ['token' => 'token-fcm-123', 'plataforma' => 'android']);
        $this->actingAs($this->encargado)
            ->postJson('/api/v1/auth/dispositivos', ['token' => 'token-fcm-123', 'plataforma' => 'android']);

        $this->assertSame([], $this->almacen->tokensDe($this->alumno->id));
        $this->assertSame(['token-fcm-123'], $this->almacen->tokensDe($this->encargado->id));
    }

    public function test_sin_token_o_con_plataforma_desconocida_responde_422(): void
    {
        $this->actingAs($this->alumno)
            ->postJson('/api/v1/auth/dispositivos', ['plataforma' => 'ios'])
            ->assertUnprocessable()
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonValidationErrors(['token', 'plataforma'], 'error.campos');
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->postJson('/api/v1/auth/dispositivos', ['token' => 'x', 'plataforma' => 'android'])
            ->assertUnauthorized();
    }
}
