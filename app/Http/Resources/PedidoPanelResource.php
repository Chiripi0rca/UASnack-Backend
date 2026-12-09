<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// #112 (HU-21): un pedido en la Cola de pedidos del panel. Lo que necesita la tienda para prepararlo:
// qué lleva (con extras y quitables), para qué hora y si el alumno ya llegó.
// Del alumno solo va el nombre de pila y la inicial: nunca correo ni teléfono (§13.8). Tampoco el PIN.
class PedidoPanelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $alumno = $this->usuario;

        return [
            'codigo_pedido' => $this->codigo_pedido,
            'estado' => $this->estado->value,
            'total' => $this->total,
            'modo_retiro' => $this->modo_retiro,
            'fecha' => $this->franja_inicio?->format('Y-m-d'),
            'franja_inicio' => $this->franja_inicio?->format('H:i'),
            'franja_fin' => $this->franja_fin?->format('H:i'),
            'tiempo_estimado_min' => $this->tiempo_estimado_min,
            'alumno' => $alumno ? trim($alumno->nombre.' '.mb_substr((string) $alumno->apellido, 0, 1).'.') : null,
            // HU-15: el alumno ya está en el mostrador (el panel lo resalta)
            'llego' => $this->llego_en !== null,
            'creado_en' => $this->creado_en?->toIso8601String(),
            'aceptado_en' => $this->aceptado_en?->toIso8601String(),
            'listo_en' => $this->listo_en?->toIso8601String(),
            'motivo_rechazo' => $this->motivo_rechazo,
            'lineas' => $this->detalle->map(fn ($linea) => [
                'producto' => $linea->producto?->nombre,
                'cantidad' => $linea->cantidad,
                'extras' => collect($linea->extras ?? [])->pluck('nombre')->values(),
                'quitables' => collect($linea->quitables ?? [])->pluck('nombre')->values(),
            ])->values(),
        ];
    }
}
