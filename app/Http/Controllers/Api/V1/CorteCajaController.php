<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CorteCajaRequest;
use App\Models\CorteCaja;
use App\Services\CorteCajaService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

// #124 (HU-27, T-71): el corte de caja de la tienda del encargado. Prefijo /tienda (encargado + tenant).
class CorteCajaController extends Controller
{
    public function __construct(
        private CorteCajaService $cortes,
        private Tenant $tenant,
    ) {
    }

    // GET /tienda/corte?fecha=2026-12-03
    // Si la tarea nocturna ya cerró ese día, regresa lo guardado (cerrado: true).
    // Si no (hoy, o un día que todavía no se consolida), lo calcula al momento (cerrado: false).
    // Siempre de la tienda del encargado: no hay forma de pedir la de otra (§13.1).
    public function mostrar(CorteCajaRequest $request): JsonResponse
    {
        $idTienda = $this->tenant->idTienda;
        $fecha = $request->validated('fecha') ?? $this->cortes->hoy();

        // Con el global scope (#163) solo puede salir el corte de su tienda
        $guardado = CorteCaja::whereDate('fecha', $fecha)->first();
        $cifras = $guardado
            ? $guardado->only(['total_vendido', 'pedidos_entregados', 'pedidos_no_recogidos', 'monto_reembolsado'])
            : $this->cortes->calcular($idTienda, $fecha);

        $pagos = $this->cortes->pagosDelDia($idTienda, $fecha)->map(fn ($pago) => [
            'codigo_pedido' => $pago->pedido?->codigo_pedido,
            'monto' => $pago->monto,
            'estado' => $pago->estado->value,
            'cobrado_en' => $pago->creado_en?->toIso8601String(),
            'reembolsado_en' => $pago->reembolsado_en?->toIso8601String(),
        ]);

        return response()->json(['datos' => [
            'fecha' => $fecha,
            'cerrado' => $guardado !== null,
            'cerrado_en' => $guardado?->cerrado_en?->toIso8601String(),
            'total_vendido' => (string) $cifras['total_vendido'],
            'pedidos_entregados' => (int) $cifras['pedidos_entregados'],
            'pedidos_no_recogidos' => (int) $cifras['pedidos_no_recogidos'],
            'monto_reembolsado' => (string) $cifras['monto_reembolsado'],
            'total_neto' => number_format((float) $cifras['total_vendido'] - (float) $cifras['monto_reembolsado'], 2, '.', ''),
            'pagos' => $pagos,
        ]]);
    }
}
