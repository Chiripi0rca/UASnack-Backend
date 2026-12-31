<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tareas programadas. Las corre el contenedor "scheduler" de docker-compose (php artisan schedule:work).
// withoutOverlapping: si una corrida tarda más que el intervalo, la siguiente no arranca encima.

// #180: pedidos sin pagar → se cancelan y devuelven stock y cocina
Schedule::command('pedidos:limpiar-pendientes')->everyMinute()->withoutOverlapping();

// #180: pagos cuyo aviso de Stripe no llegó, y cobros por devolver
Schedule::command('pagos:reconciliar')->everyFifteenMinutes()->withoutOverlapping();

// #116 (HU-17): pedidos LISTO que nadie recogió → NO_RECOGIDO y falta al alumno
Schedule::command('pedidos:expirar')->everyMinute()->withoutOverlapping();

// #123 (HU-27): corte de caja del día anterior de cada tienda, al pasar la medianoche de Mazatlán
Schedule::command('cortes:consolidar')->dailyAt('00:05')->timezone('America/Mazatlan')->withoutOverlapping();

// #143 (HU-29): curva de demanda por franja (últimas 4 semanas), después del corte de caja
Schedule::command('demanda:agregar')->dailyAt('00:15')->timezone('America/Mazatlan')->withoutOverlapping();
