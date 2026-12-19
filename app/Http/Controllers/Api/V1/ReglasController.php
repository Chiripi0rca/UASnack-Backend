<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ActualizarReglasRequest;
use App\Models\ReglasFacultad;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

// #127 (HU-32): reglas de la facultad del administrador. Prefijo /admin: solo el administrador (CA-03).
// Lo que cambie aquí aplica hacia adelante (CA-02): cada falta guardó su consecuencia al registrarse
// y cada pedido LISTO, su ventana. Nada se recalcula.
class ReglasController extends Controller
{
    public function __construct(private Tenant $tenant)
    {
    }

    // GET /admin/reglas → { datos: { ventana_recogida_min, ventana_reducida_min, faltas_ventana_reducida,
    //   faltas_bloqueo, dias_bloqueo, faltas_bloqueo_periodo, pedidos_para_caducar, horario_apertura,
    //   horario_cierre, duracion_franja_min, actualizado_en } }
    public function mostrar(): JsonResponse
    {
        return $this->respuesta(ReglasFacultad::deFacultad($this->tenant->idFacultad));
    }

    // PUT /admin/reglas con el formulario completo → las reglas guardadas
    public function actualizar(ActualizarReglasRequest $request): JsonResponse
    {
        $reglas = ReglasFacultad::deFacultad($this->tenant->idFacultad);
        $reglas->fill($request->validated());
        $reglas->id_facultad = $this->tenant->idFacultad;
        $reglas->actualizado_por = $request->user()->id;
        $reglas->actualizado_en = now();
        $reglas->save();

        return $this->respuesta($reglas);
    }

    private function respuesta(ReglasFacultad $reglas): JsonResponse
    {
        $datos = $reglas->only(ReglasFacultad::EDITABLES);
        $datos['horario_apertura'] = substr((string) $reglas->horario_apertura, 0, 5);
        $datos['horario_cierre'] = substr((string) $reglas->horario_cierre, 0, 5);
        $datos['actualizado_en'] = $reglas->actualizado_en?->toIso8601String();

        return response()->json(['datos' => $datos]);
    }
}
