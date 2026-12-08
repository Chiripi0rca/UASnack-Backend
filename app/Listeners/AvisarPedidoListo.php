<?php

namespace App\Listeners;

use App\Events\PedidoListo;
use App\Services\NotificacionService;
use App\Services\Notificaciones\Plantillas;

// #82 (HU-13): "Tu pedido está listo". Push con el folio y la tienda (CA-03) y los minutos que tiene
// para recogerlo. Si el push no llega, el alumno ve el estado al abrir la app (CA-02, GET /pedidos/{codigo}).
// Laravel lo registra solo (busca los listeners en app/Listeners por el tipo del evento).
class AvisarPedidoListo
{
    public function __construct(private NotificacionService $avisos)
    {
    }

    public function handle(PedidoListo $evento): void
    {
        $pedido = $evento->pedido;

        $this->avisos->notificar($pedido->usuario, Plantillas::PEDIDO_LISTO, [
            'codigo_pedido' => $pedido->codigo_pedido,
            'tienda' => $pedido->tienda->nombre,
            'minutos' => (int) config('uasnack.minutos_para_recoger'),
        ]);
    }
}
