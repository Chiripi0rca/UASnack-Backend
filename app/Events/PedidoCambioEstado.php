<?php

namespace App\Events;

use App\Models\Pedido;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// #78 (HU-12): el pedido cambió de estado. Se emite por Reverb para que la pantalla de seguimiento
// se actualice sola, sin recargar.
//   - ShouldBroadcast: se manda desde la cola (contenedor "queue"); si Reverb tarda, el pedido no espera.
//   - ShouldDispatchAfterCommit: sale solo cuando la transacción del pedido ya se guardó. Si se
//     deshace, nadie recibe un estado que nunca existió.
// #110: también va al canal de la tienda, para que la Cola de pedidos del panel se actualice sola.
// El mensaje lleva solo el estado. Al recibirlo, el cliente vuelve a pedir GET /pedidos/{codigo}
// (#79): así, si se perdió un mensaje (sin señal), el estado correcto llega igual al reconectar.
class PedidoCambioEstado implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Pedido $pedido)
    {
    }

    // Dos canales privados (routes/channels.php):
    //   pedido.{codigo}      → el alumno dueño y su tienda (#78, pantalla de Seguimiento)
    //   tienda.{id}.pedidos  → el encargado de la tienda (#110, Cola de pedidos del panel)
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("pedido.{$this->pedido->codigo_pedido}"),
            new PrivateChannel("tienda.{$this->pedido->id_tienda}.pedidos"),
        ];
    }

    // Nombre con el que lo escuchan los clientes: .EstadoCambiado (Echo) / EstadoCambiado (Android)
    public function broadcastAs(): string
    {
        return 'EstadoCambiado';
    }

    public function broadcastWith(): array
    {
        return [
            'codigo_pedido' => $this->pedido->codigo_pedido,
            'estado' => $this->pedido->estado->value,
            'tiempo_estimado_min' => $this->pedido->tiempo_estimado_min,
        ];
    }
}
