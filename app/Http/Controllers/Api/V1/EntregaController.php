<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ValidarEntregaRequest;
use App\Http\Resources\PedidoPanelResource;
use App\Models\Pedido;
use App\Models\Tienda;
use App\Services\CodigoRetiroService;
use App\Services\PedidoService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

// #121 (HU-23): el rail de entrega del panel (#122). Prefijo /tienda (encargado + tenant).
class EntregaController extends Controller
{
    public function __construct(
        private PedidoService $pedidos,
        private CodigoRetiroService $codigos,
        private Tenant $tenant,
    ) {
    }

    // POST /tienda/entregas/validar → el pedido ya ENTREGADO, con la forma de la Cola (#112).
    // Con QR se revisa la firma y la vigencia del token (#86) y no se pide PIN.
    // Errores (todos con { error: { codigo, mensaje } }):
    //   422 QR_INVALIDO, QR_VENCIDO, PIN_INCORRECTO ("Quedan 3 intentos.")
    //   404 si el folio no es de esta tienda · 409 PEDIDO_NO_LISTO, VENTANA_VENCIDA · 423 PIN_BLOQUEADO
    public function validar(ValidarEntregaRequest $request): JsonResponse
    {
        $qr = $request->validated('qr');
        $folio = $qr ? $this->codigos->folioDelQr($qr) : $request->validated('codigo_pedido');

        // Con el global scope (#163) un folio de otra tienda no aparece: 404
        $pedido = Pedido::where('codigo_pedido', $folio)->firstOrFail();
        $tienda = Tienda::withoutGlobalScopes()->findOrFail($this->tenant->idTienda);

        $pedido = $this->pedidos->entregar($pedido, $tienda, $qr ? null : $request->validated('pin'), $request->user()->id);
        $pedido->load(['usuario', 'detalle.producto' => fn ($consulta) => $consulta->withoutGlobalScopes()]);

        return response()->json(['datos' => new PedidoPanelResource($pedido)]);
    }
}
