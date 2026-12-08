<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CrearPedidoRequest;
use App\Http\Resources\PedidoResource;
use App\Http\Resources\SeguimientoPedidoResource;
use App\Models\Pedido;
use Illuminate\Http\Request;
use App\Services\PedidoService;
use Illuminate\Http\JsonResponse;

// Pedidos del alumno.
class PedidoController extends Controller
{
    public function __construct(private PedidoService $pedidos)
    {
    }

    // POST /pedidos con el header Idempotency-Key. Responde 201, o 200 si la clave se repite (#74).
    //   Envía:  { id_tienda, modo_retiro, franja, lineas: [{ id_producto, cantidad, extras, quitables }] }
    //   Regresa: { datos: { codigo_pedido, estado, total, franja_inicio, franja_fin,
    //                       pago: { client_secret, stripe_account } } }
    public function crear(CrearPedidoRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $pedido = $this->pedidos->crear(
            $request->user(),
            $datos['id_tienda'],
            $datos['lineas'],
            $datos['modo_retiro'],
            $request->franja(),
            $request->attributes->get('clave_idempotencia'),
        );

        return response()->json(['datos' => new PedidoResource($pedido)], $pedido->wasRecentlyCreated ? 201 : 200);
    }

    // #79 (HU-12): GET /pedidos/{codigo}. El pedido para la pantalla de Seguimiento.
    // Al abrir la pantalla, y cada vez que llega un aviso por el canal pedido.{codigo} (#78) o se
    // recupera la conexión, la app lo vuelve a pedir: así siempre muestra el estado real.
    // Un pedido ajeno responde 404, igual que uno que no existe (§13.1).
    public function mostrar(Request $request, string $codigo): JsonResponse
    {
        return response()->json(['datos' => new SeguimientoPedidoResource($this->pedidoDelAlumno($request, $codigo))]);
    }

    // #95 (HU-16): POST /pedidos/{codigo}/cancelar. Cancela sin penalización mientras la tienda no lo
    // acepta y devuelve el dinero a la tarjeta. Responde el pedido ya cancelado (misma forma que GET).
    // Ya aceptado: 409 NO_CANCELABLE. Ajeno: 404.
    public function cancelar(Request $request, string $codigo): JsonResponse
    {
        $this->pedidos->cancelarPorUsuario($this->pedidoDelAlumno($request, $codigo));

        return $this->mostrar($request, $codigo);
    }

    // El pedido con ese folio, solo si es del alumno que pregunta.
    private function pedidoDelAlumno(Request $request, string $codigo): Pedido
    {
        return Pedido::where('codigo_pedido', $codigo)
            ->where('id_usuario', $request->user()->id)
            ->with(['tienda', 'pagos', 'detalle.producto' => fn ($consulta) => $consulta->withoutGlobalScopes()])
            ->firstOrFail();
    }
}
