<?php

namespace App\Http\Requests;

use App\Enums\EstadoPedido;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// #112: GET /tienda/pedidos?estado=ACEPTADO. Sin estado, regresa la cola activa.
class ColaPedidosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'estado' => ['sometimes', Rule::enum(EstadoPedido::class)],
        ];
    }
}
