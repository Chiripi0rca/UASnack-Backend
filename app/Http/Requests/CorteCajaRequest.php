<?php

namespace App\Http\Requests;

use App\Services\CorteCajaService;
use Illuminate\Foundation\Http\FormRequest;

// #124 (HU-27): GET /tienda/corte?fecha=AAAA-MM-DD. Sin fecha, el día de hoy (Mazatlán).
class CorteCajaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $hoy = app(CorteCajaService::class)->hoy();

        return [
            'fecha' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.$hoy],
        ];
    }

    public function messages(): array
    {
        return [
            'fecha.date_format' => 'La fecha va como AAAA-MM-DD.',
            'fecha.before_or_equal' => 'No hay corte de un día que no ha pasado.',
        ];
    }
}
