<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RepetirPedidoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// #129 (HU-18): GET /pedidos/ultimo/repetir[?id_tienda=3]
// → { datos: { codigo_pedido, pedido_el, tienda: { id, nombre, activa },
//              lineas: [{ id_producto, producto, cantidad, extras: [{id,nombre,precio}], quitables: [{id,nombre}],
//                         precio_unitario, subtotal, disponible, aviso }],
//              total, todo_disponible } }
// No crea nada: la app llena su carrito con las líneas disponibles y avisa las demás (CA-03).
// Sin pedidos previos: 404 SIN_PEDIDOS (la app esconde el bloque).
class RepetirPedidoController extends Controller
{
    public function mostrar(Request $request, RepetirPedidoService $repetir): JsonResponse
    {
        $idTienda = $request->integer('id_tienda') ?: null;

        return response()->json(['datos' => $repetir->carritoDelUltimo($request->user(), $idTienda)]);
    }
}
