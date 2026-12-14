<?php

namespace App\Console\Commands;

use App\Services\PedidoService;
use Illuminate\Console\Command;

// #116 (HU-17): pasa a NO_RECOGIDO los pedidos LISTO cuya ventana de recogida ya venció y le registra
// la falta al alumno (§8 E). Corre cada minuto (routes/console.php).
class ExpirarPedidos extends Command
{
    protected $signature = 'pedidos:expirar';

    protected $description = 'Marca como no recogidos los pedidos listos cuya ventana venció y registra la falta';

    public function handle(PedidoService $pedidos): int
    {
        $this->info('Pedidos no recogidos: '.$pedidos->expirarVencidos().'.');

        return self::SUCCESS;
    }
}
