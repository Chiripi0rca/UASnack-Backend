<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// #127 (HU-32): PUT /admin/reglas. Se manda el formulario completo.
// La escalera tiene que subir: ventana reducida < bloqueo < bloqueo del semestre.
class ActualizarReglasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ventana_recogida_min' => ['required', 'integer', 'between:5,60'],
            'ventana_reducida_min' => ['required', 'integer', 'min:1', 'lte:ventana_recogida_min'],
            'faltas_ventana_reducida' => ['required', 'integer', 'between:1,20'],
            'faltas_bloqueo' => ['required', 'integer', 'gt:faltas_ventana_reducida', 'max:20'],
            'dias_bloqueo' => ['required', 'integer', 'between:1,60'],
            'faltas_bloqueo_periodo' => ['required', 'integer', 'gt:faltas_bloqueo', 'max:20'],
            'pedidos_para_caducar' => ['required', 'integer', 'between:1,50'],
            'horario_apertura' => ['required', 'date_format:H:i'],
            'horario_cierre' => ['required', 'date_format:H:i', 'after:horario_apertura'],
            'duracion_franja_min' => ['required', 'integer', 'in:5,10,15,20,30'],
        ];
    }

    public function messages(): array
    {
        return [
            'ventana_reducida_min.lte' => 'La ventana reducida no puede ser mayor que la normal.',
            'faltas_bloqueo.gt' => 'El bloqueo tiene que empezar con más faltas que la ventana reducida.',
            'faltas_bloqueo_periodo.gt' => 'El bloqueo del semestre tiene que empezar con más faltas que el bloqueo temporal.',
            'horario_cierre.after' => 'La hora de cierre tiene que ser después de la de apertura.',
            'duracion_franja_min.in' => 'La franja dura 5, 10, 15, 20 o 30 minutos.',
        ];
    }
}
