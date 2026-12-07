<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\EnviarPushNotificacion;
use App\Mail\AvisoPedidoMail;
use App\Services\NotificacionService;
use App\Services\Notificaciones\AlmacenNotificaciones;
use App\Services\Notificaciones\EnvioFcm;
use App\Services\Notificaciones\Plantillas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PedidosDePrueba;
use Tests\Fakes\AlmacenNotificacionesEnMemoria;
use Tests\TestCase;

// #83 (HU-13): NotificacionService. notificar encola, entregar resuelve la escalera de canales
// (push → correo) y todo queda en la bitácora. FCM se simula con Http::fake.
class NotificacionesTest extends TestCase
{
    use PedidosDePrueba;
    use RefreshDatabase;

    private AlmacenNotificacionesEnMemoria $almacen;

    private string $credenciales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->almacen = new AlmacenNotificacionesEnMemoria();
        $this->instance(AlmacenNotificaciones::class, $this->almacen);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (isset($this->credenciales) && is_file($this->credenciales)) {
            unlink($this->credenciales);
        }
        parent::tearDown();
    }

    public function test_notificar_encola_el_aviso_y_no_manda_nada_en_el_momento(): void
    {
        Queue::fake();

        $this->servicio()->notificar($this->alumno, Plantillas::PEDIDO_LISTO, $this->datos());

        Queue::assertPushed(EnviarPushNotificacion::class, fn ($job) => $job->idUsuario === $this->alumno->id
            && $job->plantilla === Plantillas::PEDIDO_LISTO
            && $job->datos['codigo_pedido'] === 'TA-2451');
        Http::assertNothingSent();
    }

    public function test_una_plantilla_que_no_existe_truena_al_notificar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->servicio()->notificar($this->alumno, 'no_existe');
    }

    // CA HU-13: el push incluye el folio y la tienda
    public function test_con_token_registrado_el_aviso_sale_por_push_con_folio_y_tienda(): void
    {
        $this->configurarFcm();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.prueba']),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/p/messages/1']),
        ]);
        $this->servicio()->registrarToken($this->alumno, 'token-del-telefono', 'android');

        $canal = $this->servicio()->entregar($this->alumno, Plantillas::PEDIDO_LISTO, $this->datos());

        $this->assertSame('push', $canal);
        Http::assertSent(function ($peticion) {
            if (! str_contains($peticion->url(), 'fcm.googleapis.com')) {
                return false;
            }
            $mensaje = $peticion['message'];

            return $peticion->hasHeader('Authorization', 'Bearer ya29.prueba')
                && $mensaje['token'] === 'token-del-telefono'
                && $mensaje['notification']['title'] === 'Tu pedido está listo'
                && str_contains($mensaje['notification']['body'], 'Cafetería Central')
                && str_contains($mensaje['notification']['body'], 'TA-2451')
                && $mensaje['data']['codigo_pedido'] === 'TA-2451';
        });
        Mail::assertNothingSent();
        $this->assertSame('push', $this->almacen->avisos[0]['canal']);
        $this->assertSame('enviado', $this->almacen->avisos[0]['resultado']);
    }

    // Escalera de canales: sin push, por correo institucional
    public function test_sin_dispositivo_registrado_el_aviso_sale_por_correo(): void
    {
        $this->configurarFcm();
        Http::fake();

        $canal = $this->servicio()->entregar($this->alumno, Plantillas::PEDIDO_LISTO, $this->datos());

        $this->assertSame('correo', $canal);
        Mail::assertSent(AvisoPedidoMail::class, fn ($correo) => $correo->hasTo('ana@info.uas.edu.mx')
            && str_contains($correo->cuerpo, 'TA-2451'));
        Http::assertNothingSent();
    }

    public function test_sin_fcm_configurado_el_aviso_sale_por_correo(): void
    {
        config(['services.fcm.project_id' => null, 'services.fcm.credentials' => null]);
        Http::fake();
        $this->servicio()->registrarToken($this->alumno, 'token-del-telefono', 'android');

        $this->assertSame('correo', $this->servicio()->entregar($this->alumno, Plantillas::PEDIDO_ACEPTADO, $this->datos()));
        Http::assertNothingSent();
    }

    // Un token que FCM ya no reconoce se borra y el aviso baja al correo
    public function test_un_token_invalido_se_borra_y_se_avisa_por_correo(): void
    {
        $this->configurarFcm();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.prueba']),
            'fcm.googleapis.com/*' => Http::response([
                'error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]],
            ], 404),
        ]);
        $this->servicio()->registrarToken($this->alumno, 'token-viejo', 'android');

        $this->assertSame('correo', $this->servicio()->entregar($this->alumno, Plantillas::PEDIDO_LISTO, $this->datos()));
        $this->assertSame([], $this->almacen->tokensDe($this->alumno->id));
    }

    // §10: todo aviso queda en la bitácora, para poder defender una falta
    public function test_la_bitacora_guarda_cada_aviso_del_alumno(): void
    {
        config(['services.fcm.project_id' => null]);
        $servicio = $this->servicio();
        $servicio->entregar($this->alumno, Plantillas::PEDIDO_ACEPTADO, $this->datos());
        $servicio->entregar($this->alumno, Plantillas::PEDIDO_LISTO, $this->datos());

        $bitacora = $servicio->bitacora($this->alumno);

        $this->assertCount(2, $bitacora);
        $this->assertSame(['pedido_aceptado', 'pedido_listo'], $bitacora->pluck('plantilla')->all());
        $this->assertSame('TA-2451', $bitacora[1]['datos']['codigo_pedido']);
    }

    public function test_registrar_el_mismo_token_dos_veces_no_lo_duplica(): void
    {
        $this->servicio()->registrarToken($this->alumno, 'token-del-telefono', 'android');
        $this->servicio()->registrarToken($this->alumno, 'token-del-telefono', 'android');

        $this->assertSame(['token-del-telefono'], $this->almacen->tokensDe($this->alumno->id));
    }

    // El job de la cola entrega el aviso
    public function test_el_job_de_la_cola_entrega_el_aviso(): void
    {
        config(['services.fcm.project_id' => null]);

        (new EnviarPushNotificacion($this->alumno->id, Plantillas::PEDIDO_LISTO, $this->datos()))
            ->handle($this->servicio());

        Mail::assertSent(AvisoPedidoMail::class);
        $this->assertCount(1, $this->almacen->avisos);
    }

    private function servicio(): NotificacionService
    {
        return app(NotificacionService::class);
    }

    private function datos(): array
    {
        return ['codigo_pedido' => 'TA-2451', 'tienda' => 'Cafetería Central', 'minutos' => 15];
    }

    // FCM "configurado": un .json de cuenta de servicio cualquiera y el token de acceso de Google ya en
    // caché (así la prueba no firma nada ni habla con Google; el Http::fake atrapa el envío).
    private function configurarFcm(): void
    {
        $this->credenciales = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credenciales, json_encode(['client_email' => 'push@proyecto.iam.gserviceaccount.com']));
        config(['services.fcm.project_id' => 'proyecto', 'services.fcm.credentials' => $this->credenciales]);
        Cache::put('fcm:token-de-acceso', 'ya29.prueba', 60);
    }
}
