<?php

namespace App\Http\Resources;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// #79 (HU-12): el pedido como lo ve el alumno en la pantalla de Seguimiento (GET /pedidos/{codigo}).
// Lleva todo lo que pinta la tarjeta de estado y la línea de tiempo. Sin PIN: ese sale solo con el
// pedido en LISTO y por su propio endpoint (HU-14, §6.2).
// Las horas de la línea de tiempo van en ISO 8601; la franja, como hora de pared de la tienda ("11:30").
class SeguimientoPedidoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pago = $this->pagos->sortByDesc('id')->first();

        return [
            'codigo_pedido' => $this->codigo_pedido,
            'estado' => $this->estado->value,
            'total' => $this->total,
            'modo_retiro' => $this->modo_retiro,
            'fecha' => $this->franja_inicio?->format('Y-m-d'),
            'franja_inicio' => $this->franja_inicio?->format('H:i'),
            'franja_fin' => $this->franja_fin?->format('H:i'),
            // "voy saliendo": minutos que debería tardar desde que entró a cocina (§7.3)
            'tiempo_estimado_min' => $this->tiempo_estimado_min,
            'tienda' => [
                'id' => $this->tienda->id,
                'nombre' => $this->tienda->nombre,
            ],
            'lineas' => $this->detalle->map(fn ($linea) => [
                'producto' => $linea->producto?->nombre,
                'cantidad' => $linea->cantidad,
                'subtotal' => $linea->subtotal,
            ])->values(),
            // Cuándo pasó cada paso; null si todavía no pasa
            'linea_de_tiempo' => [
                'creado_en' => $this->creado_en?->toIso8601String(),
                'aceptado_en' => $this->aceptado_en?->toIso8601String(),
                // #91 (HU-15): cuándo avisó "ya llegué"; null si no ha avisado
                'llego_en' => $this->llego_en?->toIso8601String(),
                'listo_en' => $this->listo_en?->toIso8601String(),
                'entregado_en' => $this->entregado_en?->toIso8601String(),
                'cancelado_en' => $this->cancelado_en?->toIso8601String(),
            ],
            // #87 (HU-14): hasta cuándo se guarda el pedido LISTO (cuenta regresiva); null antes de LISTO
            'vence_en' => $this->vence_en?->toIso8601String(),
            'motivo_rechazo' => $this->motivo_rechazo,
            // HU-16: el botón "Cancelar" solo se muestra mientras la tienda no lo acepta
            'puede_cancelar' => $this->resource->sePuedeCancelar(),
            // #91 (HU-15): el botón "Ya llegué" se muestra con el pedido aceptado o en preparación
            // y mientras no haya avisado
            'puede_avisar_llegada' => $this->resource->puedeAvisarLlegada() && $this->llego_en === null,
            // HU-10: "Reembolso aplicado" cuando el dinero ya regresó a la tarjeta
            'reembolsado' => $pago?->estado === EstadoPago::Reembolsado,
            // #134 (HU-19): ya entregado y sin calificar → la app ofrece calificar (siempre se puede omitir)
            'puede_calificar' => $this->estado === EstadoPedido::Entregado && $this->calificacion === null,
            'calificacion' => $this->calificacion ? [
                'estrellas' => $this->calificacion->estrellas,
                'comentario' => $this->calificacion->comentario,
            ] : null,
        ];
    }
}
