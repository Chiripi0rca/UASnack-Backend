<?php

namespace App\Http\Requests;

use App\Models\Producto;
use App\Support\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// #138 (HU-20): PUT /tienda/descuentos. Se manda la lista COMPLETA de descuentos de la tienda (§7.6):
// los que traen id se actualizan, los que no traen id se crean y los que ya no vienen se borran.
// Los pedidos ya cobrados no cambian: su descuento quedó congelado en detalle_pedido.
class ActualizarDescuentosRequest extends FormRequest
{
    public const MAXIMO_DESCUENTOS = 50;

    // Más de esto ya no es "abaratar la franja valle": evita regalar el producto por un error de dedo
    public const MAXIMO_PORCENTAJE = 90;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'descuentos' => ['present', 'array', 'max:'.self::MAXIMO_DESCUENTOS],
            'descuentos.*.id' => ['nullable', 'integer'],
            'descuentos.*.porcentaje' => ['required', 'integer', 'between:1,'.self::MAXIMO_PORCENTAJE],
            'descuentos.*.hora_inicio' => ['required', 'date_format:H:i'],
            'descuentos.*.hora_fin' => ['required', 'date_format:H:i'],
            'descuentos.*.dias_semana' => ['required', 'array', 'min:1', 'max:7'],
            'descuentos.*.dias_semana.*' => ['integer', 'between:0,6'],
            'descuentos.*.id_categoria' => ['nullable', 'integer', 'exists:categorias,id'],
            'descuentos.*.id_producto' => ['nullable', 'integer'],
            'descuentos.*.vigente_desde' => ['required', 'date_format:Y-m-d'],
            'descuentos.*.vigente_hasta' => ['nullable', 'date_format:Y-m-d'],
            'descuentos.*.activo' => ['required', 'boolean'],
        ];
    }

    // Lo que depende de otro campo del mismo descuento, o de la tienda
    public function after(): array
    {
        return [function (Validator $validator) {
            $idTienda = app(Tenant::class)->idTienda;

            foreach ((array) $this->input('descuentos', []) as $i => $d) {
                if (! is_array($d)) {
                    continue;
                }
                // "distinct" compararía los días de TODOS los descuentos juntos: se revisa uno por uno
                if (is_array($d['dias_semana'] ?? null) && count($d['dias_semana']) !== count(array_unique($d['dias_semana']))) {
                    $validator->errors()->add("descuentos.{$i}.dias_semana", 'Un día está repetido.');
                }
                if (isset($d['hora_inicio'], $d['hora_fin']) && $d['hora_fin'] <= $d['hora_inicio']) {
                    $validator->errors()->add("descuentos.{$i}.hora_fin", 'La hora final debe ser después de la inicial.');
                }
                if (! empty($d['vigente_hasta']) && isset($d['vigente_desde']) && $d['vigente_hasta'] < $d['vigente_desde']) {
                    $validator->errors()->add("descuentos.{$i}.vigente_hasta", 'La vigencia no puede terminar antes de empezar.');
                }
                // un producto de otra tienda no se puede rebajar desde aquí
                if (! empty($d['id_producto']) && ! Producto::withoutGlobalScopes()
                    ->where('id', $d['id_producto'])->where('id_tienda', $idTienda)->exists()) {
                    $validator->errors()->add("descuentos.{$i}.id_producto", 'Ese producto no es de tu tienda.');
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'descuentos.present' => 'Manda la lista de descuentos (puede ir vacía).',
            'descuentos.max' => 'No puedes tener más de '.self::MAXIMO_DESCUENTOS.' descuentos.',
            'descuentos.*.porcentaje.required' => 'Indica el porcentaje.',
            'descuentos.*.porcentaje.between' => 'El porcentaje va de 1 a '.self::MAXIMO_PORCENTAJE.'.',
            'descuentos.*.hora_inicio.date_format' => 'La hora va como HH:MM.',
            'descuentos.*.hora_fin.date_format' => 'La hora va como HH:MM.',
            'descuentos.*.dias_semana.required' => 'Elige al menos un día.',
            'descuentos.*.dias_semana.min' => 'Elige al menos un día.',
            'descuentos.*.dias_semana.*.between' => 'Los días van de 0 (domingo) a 6 (sábado).',
            'descuentos.*.id_categoria.exists' => 'Esa categoría no existe.',
            'descuentos.*.vigente_desde.required' => 'Indica desde cuándo vale.',
            'descuentos.*.vigente_desde.date_format' => 'La fecha va como AAAA-MM-DD.',
            'descuentos.*.vigente_hasta.date_format' => 'La fecha va como AAAA-MM-DD.',
        ];
    }
}
