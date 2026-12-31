<?php

namespace App\Services;

use App\Documents\LogActividad;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

// #120: escribe y lee la bitácora de actividad (logs_actividad en MongoDB, §5.2).
// Va aparte para que las pruebas la cambien por una en memoria: ahí no hay Mongo.
// Si Mongo falla, el evento se reporta pero la operación sigue: la bitácora nunca detiene una entrega.
class BitacoraActividad
{
    public const PIN_FALLIDO = 'pin_fallido';

    // #143 (HU-29): un alumno quiso una hora que ya estaba llena. datos: { franja: 'Y-m-d H:i', minutos }
    public const FRANJA_LLENA = 'franja_llena';

    public function registrar(string $tipo, ?int $idUsuario, ?int $idTienda, array $datos = []): void
    {
        try {
            LogActividad::create([
                'tipo' => $tipo,
                'id_usuario' => $idUsuario,
                'id_tienda' => $idTienda,
                'datos' => $datos,
            ]);
        } catch (Throwable $error) {
            report($error);
        }
    }

    // Eventos de ese tipo y esa tienda entre dos fechas, del más viejo al más nuevo.
    public function eventos(string $tipo, int $idTienda, Carbon $desde, Carbon $hasta): Collection
    {
        return LogActividad::where('tipo', $tipo)
            ->where('id_tienda', $idTienda)
            ->whereBetween('creado_en', [$desde, $hasta])
            ->orderBy('creado_en')
            ->get()
            ->map(fn (LogActividad $log) => [
                'id_usuario' => $log->id_usuario,
                'datos' => $log->datos,
                'creado_en' => Carbon::parse($log->creado_en),
            ]);
    }
}
