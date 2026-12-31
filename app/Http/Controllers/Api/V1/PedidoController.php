<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CalificarPedidoRequest;
use App\Http\Requests\CrearPedidoRequest;
use App\Http\Resources\PedidoResource;
use App\Http\Resources\SeguimientoPedidoResource;
use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\Pedido;
use App\Services\CalificacionService;
use App\Services\CodigoRetiroService;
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

    // #91 (HU-15): POST /pedidos/{codigo}/llegue. El alumno avisa que ya está en el mostrador.
    // Responde el pedido (misma forma que GET), con llego_en ya sellado. No cambia el estado.
    // Sin aceptar, ya listo o terminado: 409 NO_PUEDE_AVISAR_LLEGADA. Ajeno: 404.
    public function llegue(Request $request, string $codigo): JsonResponse
    {
        $this->pedidos->marcarLlegada($this->pedidoDelAlumno($request, $codigo));

        return $this->mostrar($request, $codigo);
    }

    // #87 (HU-14): GET /pedidos/{codigo}/retiro. El código para recoger: PIN, QR y hasta cuándo vale.
    // Solo con el pedido LISTO y dentro de su ventana (§6.2): antes no hay nada que recoger, y ya
    // entregado o vencido el código deja de servir (CA-02): 409 CODIGO_NO_DISPONIBLE.
    // El token del QR vale pocos minutos (#86); la app vuelve a llamar aquí cuando le falta poco.
    // Ajeno: 404 (CA-01, el código solo es del dueño del pedido).
    public function retiro(Request $request, string $codigo, CodigoRetiroService $codigos): JsonResponse
    {
        $pedido = $this->pedidoDelAlumno($request, $codigo);

        if ($pedido->estado !== EstadoPedido::Listo || ! $pedido->dentroDeVentana()) {
            throw new ErrorNegocio('CODIGO_NO_DISPONIBLE', 'El código aparece cuando tu pedido está listo y mientras se guarda para ti.', 409);
        }

        $qr = $codigos->tokenQr($pedido);

        return response()->json(['datos' => [
            'codigo_pedido' => $pedido->codigo_pedido,
            'pin' => $pedido->pin_retiro,
            'qr' => $qr['token'],
            'qr_expira_en' => $qr['expira_en']->toIso8601String(),
            'vence_en' => $pedido->vence_en->toIso8601String(),
            'tienda' => ['id' => $pedido->tienda->id, 'nombre' => $pedido->tienda->nombre],
        ]]);
    }

    // #134 (HU-19): POST /pedidos/{codigo}/calificar { estrellas, comentario? } → 201 con la calificación.
    // Solo ENTREGADO (409 PEDIDO_NO_ENTREGADO) y una sola vez (409 YA_CALIFICADO). Ajeno: 404.
    public function calificar(CalificarPedidoRequest $request, string $codigo, CalificacionService $calificaciones): JsonResponse
    {
        $calificacion = $calificaciones->calificar(
            $this->pedidoDelAlumno($request, $codigo),
            (int) $request->validated('estrellas'),
            $request->validated('comentario'),
        );

        return response()->json(['datos' => [
            'codigo_pedido' => $codigo,
            'estrellas' => $calificacion->estrellas,
            'comentario' => $calificacion->comentario,
            'creado_en' => $calificacion->creado_en?->toIso8601String(),
        ]], 201);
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
