<?php

namespace Tests\Fakes;

use App\Services\BitacoraActividad;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// #120: la bitácora de actividad sin MongoDB. tests/TestCase.php la pone en todas las pruebas.
class BitacoraEnMemoria extends BitacoraActividad
{
    /** @var list<array{tipo: string, id_usuario: ?int, id_tienda: ?int, datos: array, creado_en: Carbon}> */
    public array $registros = [];

    public function registrar(string $tipo, ?int $idUsuario, ?int $idTienda, array $datos = []): void
    {
        $this->registros[] = [
            'tipo' => $tipo,
            'id_usuario' => $idUsuario,
            'id_tienda' => $idTienda,
            'datos' => $datos,
            'creado_en' => now(),
        ];
    }

    public function eventos(string $tipo, int $idTienda, Carbon $desde, Carbon $hasta): Collection
    {
        return collect($this->registros)
            ->filter(fn (array $r) => $r['tipo'] === $tipo && $r['id_tienda'] === $idTienda
                && $r['creado_en']->between($desde, $hasta))
            ->map(fn (array $r) => ['id_usuario' => $r['id_usuario'], 'datos' => $r['datos'], 'creado_en' => $r['creado_en']])
            ->values();
    }

    public function de(string $tipo): Collection
    {
        return collect($this->registros)->where('tipo', $tipo)->values();
    }
}
