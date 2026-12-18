<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// #121 (HU-23): POST /tienda/entregas/validar. Llega una de dos cosas:
//   { qr }                  → lo que leyó la cámara del rail (#122)
//   { codigo_pedido, pin }  → el folio elegido y los 4 dígitos tecleados
class ValidarEntregaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'qr' => ['required_without:codigo_pedido', 'nullable', 'string', 'max:200'],
            'codigo_pedido' => ['required_without:qr', 'nullable', 'string', 'max:20'],
            'pin' => ['required_with:codigo_pedido', 'nullable', 'string', 'digits:4'],
        ];
    }

    public function messages(): array
    {
        return [
            'qr.required_without' => 'Escanea el código o elige el pedido y escribe el PIN.',
            'codigo_pedido.required_without' => 'Elige el pedido que vas a entregar.',
            'pin.required_with' => 'Escribe el PIN de 4 dígitos.',
            'pin.digits' => 'El PIN son 4 dígitos.',
        ];
    }
}
