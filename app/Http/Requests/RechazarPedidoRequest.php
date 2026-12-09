<?php

namespace App\Http\Requests;

use App\Models\Pedido;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// #112 (HU-22): POST /tienda/pedidos/{codigo}/rechazar. El motivo es de lista cerrada (§6.4).
class RechazarPedidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'motivo' => ['required', Rule::in(Pedido::MOTIVOS_RECHAZO)],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Elige el motivo del rechazo.',
            'motivo.in' => 'Elige un motivo de la lista.',
        ];
    }
}
