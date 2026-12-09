<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EstadoPedido;
use App\Http\Controllers\Controller;
use App\Http\Requests\ColaPedidosRequest;
use App\Http\Requests\RechazarPedidoRequest;
use App\Http\Resources\PedidoPanelResource;
use App\Models\Pedido;
use App\Services\PedidoService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

// #112 (HU-21 y HU-22): Cola de pedidos del encargado. Prefijo /tienda (rol encargado_tienda + tenant).
// El global scope (#163) deja ver solo los pedidos de SU tienda: uno ajeno responde 404.
// Cada botón del panel es un paso de la máquina de estados (§6) y responde el pedido ya movido.
// Los cambios salen solos por el canal tienda.{id}.pedidos (#110): el panel no tiene que recargar.
class ColaPedidosController extends Controller
{
    // La cola activa: lo que la tienda tiene que atender ahora.
    private const ACTIVOS = [
        EstadoPedido::Pagado,
        EstadoPedido::Aceptado,
        EstadoPedido::EnPreparacion,
        EstadoPedido::Listo,
    ];

    public function __construct(private PedidoService $pedidos, private Tenant $tenant)
    {
    }

    // GET /tienda/pedidos?estado=PAGADO. Sin estado: los activos. Primero los de hora más cercana;
    // los de "voy saliendo" (sin franja) por orden de llegada.
    public function index(ColaPedidosRequest $request): JsonResponse
    {
        $estados = $request->filled('estado') ? [$request->enum('estado', EstadoPedido::class)] : self::ACTIVOS;

        $pedidos = Pedido::whereIn('estado', $estados)
            ->with(['usuario', 'detalle.producto' => fn ($consulta) => $consulta->withoutGlobalScopes()])
            ->orderByRaw('franja_inicio is null')
            ->orderBy('franja_inicio')
            ->orderBy('creado_en')
            ->orderBy('id')
            ->limit(200)
            ->get();

        // meta.id_tienda: el panel lo usa para suscribirse al canal tienda.{id}.pedidos (#110)
        return response()->json([
            'datos' => PedidoPanelResource::collection($pedidos),
            'meta' => ['id_tienda' => $this->tenant->idTienda],
        ]);
    }

    // POST /tienda/pedidos/{codigo}/aceptar → ACEPTADO
    public function aceptar(string $codigo): JsonResponse
    {
        return $this->respuesta($this->pedidos->aceptar($this->pedidoDeLaTienda($codigo)));
    }

    // POST /tienda/pedidos/{codigo}/preparar → EN_PREPARACION
    public function preparar(string $codigo): JsonResponse
    {
        return $this->respuesta($this->pedidos->preparar($this->pedidoDeLaTienda($codigo)));
    }

    // POST /tienda/pedidos/{codigo}/listo → LISTO (manda el push al alumno, #82)
    public function listo(string $codigo): JsonResponse
    {
        return $this->respuesta($this->pedidos->marcarListo($this->pedidoDeLaTienda($codigo)));
    }

    // POST /tienda/pedidos/{codigo}/rechazar { motivo } → RECHAZADO y reembolso (#114)
    public function rechazar(RechazarPedidoRequest $request, string $codigo): JsonResponse
    {
        return $this->respuesta($this->pedidos->rechazar($this->pedidoDeLaTienda($codigo), $request->validated('motivo')));
    }

    // Con el global scope: un folio de otra tienda no aparece (404).
    private function pedidoDeLaTienda(string $codigo): Pedido
    {
        return Pedido::where('codigo_pedido', $codigo)->firstOrFail();
    }

    private function respuesta(Pedido $pedido): JsonResponse
    {
        $pedido->load(['usuario', 'detalle.producto' => fn ($consulta) => $consulta->withoutGlobalScopes()]);

        return response()->json(['datos' => new PedidoPanelResource($pedido)]);
    }
}
