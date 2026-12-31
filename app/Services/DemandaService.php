<?php

namespace App\Services;

use App\Enums\EstadoPedido;
use App\Models\DemandaFranja;
use App\Models\Pedido;
use App\Models\Tienda;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// #143 (HU-29, T-90): agregación nocturna de la demanda por franja (§7.5).
// Mira las últimas 4 semanas de cada tienda y deja en demanda_por_franja el promedio por día de la semana:
//   atendida  = minutos de cocina que se vendieron (pedidos.reparto_cocina, en la franja donde se cocinaron)
//   rechazada = minutos que se perdieron por franja llena (logs_actividad, tipo franja_llena)
// Ninguna hora va escrita en el código: la curva sale de los pedidos de cada tienda.
class DemandaService
{
    public const SEMANAS = 4;

    // Pedidos que ocuparon cocina de verdad. Los cancelados y rechazados devolvieron su cupo.
    private const NO_CUENTAN = [
        EstadoPedido::PendientePago,
        EstadoPedido::CanceladoSinPago,
        EstadoPedido::CanceladoPorUsuario,
        EstadoPedido::Rechazado,
    ];

    public function __construct(private BitacoraActividad $bitacora)
    {
    }

    // Todas las tiendas activas. Regresa cuántas se consolidaron.
    public function agregarTodas(?string $hasta = null): int
    {
        $tiendas = Tienda::where('activa', true)->get();
        foreach ($tiendas as $tienda) {
            $this->agregar($tienda, $hasta);
        }

        return $tiendas->count();
    }

    // Recalcula la curva de una tienda con las 4 semanas que terminan en $hasta (Y-m-d; por omisión, ayer).
    // Reemplaza sus renglones: se puede correr las veces que sea sin duplicar.
    public function agregar(Tienda $tienda, ?string $hasta = null): void
    {
        $zona = CapacidadService::ZONA_HORARIA;
        $fin = Carbon::parse($hasta ?? now($zona)->subDay()->toDateString(), $zona)->endOfDay();
        $inicio = $fin->copy()->subDays(self::SEMANAS * 7 - 1)->startOfDay();

        $pedidos = Pedido::withoutGlobalScopes()
            ->where('id_tienda', $tienda->id)
            ->whereNotIn('estado', array_map(fn (EstadoPedido $e) => $e->value, self::NO_CUENTAN))
            ->whereNotNull('franja_inicio')
            ->get(['id', 'franja_inicio', 'reparto_cocina']);

        // la historia de la tienda empieza con su primer pedido: con eso se sabe cuántas semanas hay
        $primero = $pedidos->min(fn (Pedido $p) => $p->franja_inicio->format('Y-m-d'));
        $semanas = $primero ? min(self::SEMANAS, intdiv((int) Carbon::parse($primero)->diffInDays(Carbon::parse($fin->format("Y-m-d")), true) + 1, 7)) : 0;

        $desde = $primero ? max($inicio->format('Y-m-d'), $primero) : $inicio->format('Y-m-d');
        $dias = $this->diasPorSemana($desde, $fin->format('Y-m-d'));

        $cuentas = []; // [dia][H:i] => [pedidos, minutos, rechazados]
        $sumar = function (string $fechaHora, int $campo, float $cuanto) use (&$cuentas, $desde, $fin) {
            $momento = Carbon::parse($fechaHora);
            if ($momento->format('Y-m-d') < $desde || $momento->format('Y-m-d') > $fin->format('Y-m-d')) {
                return;
            }
            $cuentas[$momento->dayOfWeek][$momento->format('H:i')] ??= [0, 0, 0];
            $cuentas[$momento->dayOfWeek][$momento->format('H:i')][$campo] += $cuanto;
        };

        foreach ($pedidos as $pedido) {
            $sumar($pedido->franja_inicio->format('Y-m-d H:i'), 0, 1);
            foreach ((array) $pedido->reparto_cocina as $parte) {
                $sumar($parte['franja_inicio'], 1, (int) $parte['minutos']);
            }
        }

        // lo rechazado se habría cocinado justo antes de la hora que pidió el alumno
        $duracion = max(1, (int) $tienda->duracion_franja_min);
        $eventos = $this->bitacora->eventos(BitacoraActividad::FRANJA_LLENA, $tienda->id, $inicio->copy()->utc(), $fin->copy()->addDay()->utc());
        foreach ($eventos as $evento) {
            if (! empty($evento['datos']['franja'])) {
                $cocina = Carbon::parse($evento['datos']['franja'])->subMinutes($duracion)->format('Y-m-d H:i');
                $sumar($cocina, 2, (int) ($evento['datos']['minutos'] ?? 0));
            }
        }

        $ahora = now();
        DB::transaction(function () use ($tienda, $cuentas, $dias, $semanas, $ahora) {
            DemandaFranja::withoutGlobalScopes()->where('id_tienda', $tienda->id)->delete();

            $renglones = [];
            foreach ($cuentas as $dia => $franjas) {
                $veces = max(1, $dias[$dia] ?? 1);
                foreach ($franjas as $hora => [$pedidos, $minutos, $rechazados]) {
                    $renglones[] = [
                        'id_tienda' => $tienda->id,
                        'dia_semana' => $dia,
                        'franja' => $hora.':00',
                        'pedidos_promedio' => round($pedidos / $veces, 2),
                        'minutos_cocina_promedio' => round($minutos / $veces, 2),
                        'minutos_rechazados_promedio' => round($rechazados / $veces, 2),
                        'semanas' => $semanas,
                        'actualizado_en' => $ahora,
                    ];
                }
            }

            foreach (array_chunk($renglones, 200) as $lote) {
                DemandaFranja::withoutGlobalScopes()->insert($lote);
            }
        });
    }

    // Cuántas veces cae cada día de la semana entre dos fechas (para sacar el promedio por día)
    private function diasPorSemana(string $desde, string $hasta): array
    {
        $veces = array_fill(0, 7, 0);
        for ($dia = Carbon::parse($desde); $dia->format('Y-m-d') <= $hasta; $dia->addDay()) {
            $veces[$dia->dayOfWeek]++;
        }

        return $veces;
    }
}
