<?php

namespace App\Console\Commands;

use App\Services\CorteCajaService;
use Illuminate\Console\Command;

// #123 (HU-27, T-70): consolida el corte de caja de todas las tiendas.
// Corre a las 00:05 de Mazatlán y cierra el día anterior (routes/console.php).
// Se puede repetir sin duplicar: php artisan cortes:consolidar 2026-12-03
class ConsolidarCortes extends Command
{
    protected $signature = 'cortes:consolidar {fecha? : Día a cerrar (Y-m-d). Por omisión, ayer en Mazatlán}';

    protected $description = 'Genera el corte de caja diario de cada tienda';

    public function handle(CorteCajaService $cortes): int
    {
        $fecha = $this->argument('fecha')
            ?? now(CorteCajaService::ZONA_HORARIA)->subDay()->toDateString();

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! strtotime($fecha)) {
            $this->error('La fecha va como AAAA-MM-DD.');

            return self::INVALID;
        }

        $this->info("Cortes del {$fecha}: ".$cortes->consolidarDia($fecha).'.');

        return self::SUCCESS;
    }
}
