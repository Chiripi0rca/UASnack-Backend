<?php

namespace App\Events;

use App\Models\Pedido;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// #82 (HU-13): el pedido pasó a LISTO. Lo escucha AvisarPedidoListo, que manda el push prioritario.
// No sale por Reverb: de eso ya se encarga PedidoCambioEstado (#78).
// Sale hasta que se guarda la transacción: nunca se avisa de un "listo" que se deshizo.
class PedidoListo implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public Pedido $pedido)
    {
    }
}
