<?php

namespace App\Http\Requests;

use App\Models\Calificacion;
use Illuminate\Foundation\Http\FormRequest;

// #134 (HU-19): POST /pedidos/{codigo}/calificar { estrellas: 1..5, comentario?: texto }
class CalificarPedidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'estrellas' => ['required', 'integer', 'between:'.Calificacion::MIN_ESTRELLAS.','.Calificacion::MAX_ESTRELLAS],
            'comentario' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'estrellas.required' => 'Elige de 1 a 5 estrellas.',
            'estrellas.integer' => 'Elige de 1 a 5 estrellas.',
            'estrellas.between' => 'Elige de 1 a 5 estrellas.',
            'comentario.max' => 'El comentario puede tener hasta 500 caracteres.',
        ];
    }
}
