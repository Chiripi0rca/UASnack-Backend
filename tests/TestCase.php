<?php

namespace Tests;

use App\Services\BitacoraActividad;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Fakes\BitacoraEnMemoria;

abstract class TestCase extends BaseTestCase
{
    // #120: en las pruebas no hay MongoDB. La bitácora de actividad (logs_actividad) vive en memoria;
    // una prueba la consulta con app(BitacoraActividad::class)->de('pin_fallido').
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BitacoraActividad::class, new BitacoraEnMemoria());
    }
}
