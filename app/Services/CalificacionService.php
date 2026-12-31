<?php

namespace App\Services;

use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\Calificacion;
use App\Models\Pedido;
use Illuminate\Database\UniqueConstraintViolationException;

// #134 (HU-19, T-87): calificar un pedido después de recogerlo.
// - Solo ENTREGADO (CA-01 llega después de la entrega).
// - Una sola vez (CA-03): 409 YA_CALIFICADO. El índice único de #133 lo asegura aunque lleguen dos a la vez.
// - Omitir no cuesta nada (CA-02): crear un pedido nunca revisa calificaciones.
class CalificacionService
{
    public function calificar(Pedido $pedido, int $estrellas, ?string $comentario): Calificacion
    {
        if ($pedido->estado !== EstadoPedido::Entregado) {
            throw new ErrorNegocio('PEDIDO_NO_ENTREGADO', 'Puedes calificar tu pedido después de recogerlo.', 409);
        }

        if ($pedido->calificacion()->exists()) {
            $this->yaCalificado();
        }

        $comentario = $comentario !== null ? trim($comentario) : null;

        try {
            return Calificacion::create([
                'id_pedido' => $pedido->id,
                'id_usuario' => $pedido->id_usuario,
                'id_tienda' => $pedido->id_tienda,
                'estrellas' => $estrellas,
                'comentario' => $comentario === '' ? null : $comentario,
            ]);
        } catch (UniqueConstraintViolationException) {
            // dos toques casi al mismo tiempo: el segundo choca con el índice único
            $this->yaCalificado();
        }
    }

    private function yaCalificado(): never
    {
        throw new ErrorNegocio('YA_CALIFICADO', 'Ya calificaste este pedido. ¡Gracias!', 409);
    }
}
