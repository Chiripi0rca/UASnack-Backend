<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// #84: POST /auth/dispositivos. El token de FCM del teléfono (o navegador) para mandarle push.
class RegistrarDispositivoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Los tokens de FCM rondan los 160 caracteres; 4096 deja margen sin aceptar cualquier cosa.
            'token' => ['required', 'string', 'max:4096'],
            'plataforma' => ['required', 'in:android,web'],
        ];
    }

    public function messages(): array
    {
        return [
            'token.required' => 'Falta el token del dispositivo.',
            'plataforma.in' => 'La plataforma debe ser android o web.',
        ];
    }
}
