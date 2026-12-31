<?php

namespace App\Console\Commands;

use App\Services\DemandaService;
use Illuminate\Console\Command;

// #143 (HU-29, T-90): consolida la demanda por franja de todas las tiendas (§7.5).
// Corre de noche (routes/console.php). Se puede repetir: php artisan demanda:agregar 2026-12-09
class AgregarDemanda extends Command
{
    protected $signature = 'demanda:agregar {hasta? : Último día a tomar (Y-m-d). Por omisión, ayer en Mazatlán}';

    protected $description = 'Calcula la curva de demanda por franja de cada tienda (últimas 4 semanas)';

    public function handle(DemandaService $demanda): int
    {
        $hasta = $this->argument('hasta');

        if ($hasta !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) || ! strtotime($hasta))) {
            $this->error('La fecha va como AAAA-MM-DD.');

            return self::INVALID;
        }

        $this->info('Demanda consolidada de '.$demanda->agregarTodas($hasta).' tiendas.');

        return self::SUCCESS;
    }
}
