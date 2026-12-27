<?php

namespace App\Models;

use App\Enums\EstadoDescuento;
use App\Models\Scopes\DeLaTiendaDelEncargado;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

// Descuento en franja valle (§7.6, HU-20). Con el global scope (#163) el encargado solo ve los de su tienda.
// id_producto e id_categoria en NULL = todo el catálogo de la tienda.
#[ScopedBy([DeLaTiendaDelEncargado::class])]
class Descuento extends Model
{
    protected $table = 'descuentos';

    // #137: creado_en / actualizado_en en lugar de created_at / updated_at
    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $fillable = [
        'id_tienda',
        'id_producto',
        'id_categoria',
        'porcentaje',
        'hora_inicio',
        'hora_fin',
        'dias_semana',
        'vigente_desde',
        'vigente_hasta',
        'activo',
    ];

    protected $casts = [
        'porcentaje' => 'integer',
        'vigente_desde' => 'date:Y-m-d',
        'vigente_hasta' => 'date:Y-m-d',
    ];

    // #137: los descuentos de la tienda que valen en ese momento: activos, dentro de su vigencia
    // y para ese día de la semana. Falta revisar la hora (cubreHora) y el producto (aplicaA).
    // $momento va en hora de Mazatlán (CapacidadService::ZONA_HORARIA): el día de la semana es el local.
    public static function vigentesEn(int $idTienda, CarbonInterface $momento): Collection
    {
        $dia = $momento->format('Y-m-d');

        return static::withoutGlobalScopes()
            ->where('id_tienda', $idTienda)
            ->where('activo', EstadoDescuento::Activo->value)
            ->whereDate('vigente_desde', '<=', $dia)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhereDate('vigente_hasta', '>=', $dia))
            ->get()
            ->filter(fn (Descuento $d) => in_array($momento->dayOfWeek, $d->dias(), true))
            ->values();
    }

    // Días de la semana en que aplica (0 = domingo, como Carbon::dayOfWeek).
    // En la base va como JSON; se acepta también si ya viene como arreglo.
    public function dias(): array
    {
        $dias = $this->attributes['dias_semana'] ?? '[]';
        $dias = is_array($dias) ? $dias : (json_decode($dias, true) ?? []);

        return array_map('intval', $dias);
    }

    // ¿La franja que empieza a esta hora ("11:00") cae dentro del descuento? [hora_inicio, hora_fin)
    public function cubreHora(string $hora): bool
    {
        return substr($this->hora_inicio, 0, 5) <= $hora && $hora < substr($this->hora_fin, 0, 5);
    }

    // ¿Le toca a este producto? Sin producto ni categoría es para todo el catálogo.
    public function aplicaA(Producto $producto): bool
    {
        return ($this->id_producto === null || (int) $this->id_producto === (int) $producto->id)
            && ($this->id_categoria === null || (int) $this->id_categoria === (int) $producto->id_categoria);
    }
}
