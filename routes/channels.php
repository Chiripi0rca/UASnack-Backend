<?php

use App\Models\Pedido;
use App\Models\Tienda;
use App\Models\Usuario;
use Illuminate\Support\Facades\Broadcast;

// Canales de tiempo real (Reverb). TODOS son privados (§13.2): si un canal fuera público,
// cualquiera conectado al WebSocket vería los pedidos de todas las tiendas sin iniciar sesión.
// Cada callback decide quién puede escuchar. El cliente se autoriza en POST /api/v1/broadcasting/auth
// con su token de Sanctum (bootstrap/app.php).

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// #78 (HU-12): seguimiento de un pedido. Lo escuchan solo el alumno dueño del pedido
// y el encargado de la tienda que lo atiende. Cualquier otro recibe 403.
// Se busca sin el filtro del encargado (#163): aquí se decide a mano quién pasa.
Broadcast::channel('pedido.{codigo}', function (Usuario $usuario, string $codigo) {
    $pedido = Pedido::withoutGlobalScopes()->with('tienda')->where('codigo_pedido', $codigo)->first();

    return $pedido !== null
        && ($pedido->id_usuario === $usuario->id || $pedido->tienda?->id_dueno === $usuario->id);
});

// #110 (HU-21): la cola de pedidos de una tienda, en vivo. Solo la escucha el encargado de esa tienda.
// Llegan los pedidos nuevos (al pagarse) y cada cambio de estado, sin recargar el panel.
Broadcast::channel('tienda.{idTienda}.pedidos', function (Usuario $usuario, int $idTienda) {
    return Tienda::whereKey($idTienda)->where('id_dueno', $usuario->id)->exists();
});
