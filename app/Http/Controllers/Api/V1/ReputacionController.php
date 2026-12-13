<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ReputacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// #117 (HU-17): la tarjeta de reputación del Perfil.
class ReputacionController extends Controller
{
    // GET /reputacion. Solo la del alumno que pregunta.
    //   { datos: { faltas, pedidos_cumplidos, nivel, bloqueado_hasta, pedidos_para_quitar_falta,
    //              incidencias: [{ codigo_pedido, tienda, fecha, penalizacion, bloqueado_hasta }] } }
    public function mostrar(Request $request, ReputacionService $reputacion): JsonResponse
    {
        return response()->json(['datos' => $reputacion->estado($request->user())]);
    }
}
