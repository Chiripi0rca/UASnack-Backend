<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\EstadoDescuento;
use App\Exceptions\ErrorNegocio;
use App\Http\Controllers\Controller;
use App\Http\Requests\ActualizarDescuentosRequest;
use App\Models\Descuento;
use App\Services\CapacidadService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// #138 (HU-20, T-92): los descuentos en franja valle de la tienda del encargado. Prefijo /tienda.
// Con el global scope (#163) el encargado solo ve y toca los de su tienda.
class DescuentoController extends Controller
{
    public function __construct(private Tenant $tenant)
    {
    }

    // GET /tienda/descuentos → { datos: [Descuento] }
    public function index(): JsonResponse
    {
        return $this->respuesta();
    }

    // PUT /tienda/descuentos { descuentos: [...] } → la lista ya guardada, igual que el GET.
    // Con id: se actualiza · sin id: se crea · los que ya no vienen: se borran.
    // Un id que no es de esta tienda responde 404 (nunca se confirma que exista, §13.1).
    public function actualizar(ActualizarDescuentosRequest $request): JsonResponse
    {
        $lista = $request->validated('descuentos');

        DB::transaction(function () use ($lista) {
            $existentes = Descuento::query()->lockForUpdate()->get()->keyBy('id');
            $conservados = [];

            foreach ($lista as $datos) {
                $id = $datos['id'] ?? null;
                if ($id !== null && ! $existentes->has($id)) {
                    throw new ErrorNegocio('DESCUENTO_NO_ENCONTRADO', 'Uno de los descuentos ya no existe. Recarga la página.', 404);
                }

                $descuento = $id !== null ? $existentes[$id] : new Descuento(['id_tienda' => $this->tenant->idTienda]);
                $descuento->fill([
                    'porcentaje' => $datos['porcentaje'],
                    'hora_inicio' => $datos['hora_inicio'],
                    'hora_fin' => $datos['hora_fin'],
                    'dias_semana' => json_encode(array_values(array_map('intval', $datos['dias_semana']))),
                    'id_categoria' => $datos['id_categoria'] ?? null,
                    'id_producto' => $datos['id_producto'] ?? null,
                    'vigente_desde' => $datos['vigente_desde'],
                    'vigente_hasta' => $datos['vigente_hasta'] ?? null,
                    'activo' => $datos['activo'] ? EstadoDescuento::Activo->value : EstadoDescuento::Inactivo->value,
                ])->save();

                $conservados[] = $descuento->id;
            }

            Descuento::query()->whereNotIn('id', $conservados)->delete();
        });

        return $this->respuesta();
    }

    private function respuesta(): JsonResponse
    {
        $hoy = now(CapacidadService::ZONA_HORARIA);
        $vigentesHoy = Descuento::vigentesEn($this->tenant->idTienda, $hoy)->pluck('id')->all();

        $datos = Descuento::query()
            ->leftJoin('categorias', 'categorias.id', '=', 'descuentos.id_categoria')
            ->leftJoin('productos', 'productos.id', '=', 'descuentos.id_producto')
            ->orderBy('descuentos.hora_inicio')
            ->orderBy('descuentos.id')
            ->get(['descuentos.*', 'categorias.nombre as nombre_categoria', 'productos.nombre as nombre_producto'])
            ->map(fn (Descuento $d) => [
                'id' => $d->id,
                'porcentaje' => $d->porcentaje,
                'hora_inicio' => substr($d->hora_inicio, 0, 5),
                'hora_fin' => substr($d->hora_fin, 0, 5),
                'dias_semana' => $d->dias(),
                'id_categoria' => $d->id_categoria,
                'categoria' => $d->nombre_categoria,
                'id_producto' => $d->id_producto,
                'producto' => $d->nombre_producto,
                'vigente_desde' => $d->vigente_desde?->format('Y-m-d'),
                'vigente_hasta' => $d->vigente_hasta?->format('Y-m-d'),
                'activo' => $d->activo === EstadoDescuento::Activo->value,
                // vale hoy (activo, en vigencia y para este día de la semana)
                'vigente_hoy' => in_array($d->id, $vigentesHoy, true),
            ]);

        return response()->json(['datos' => $datos]);
    }
}
