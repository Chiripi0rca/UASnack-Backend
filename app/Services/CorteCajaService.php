<?php

namespace App\Services;

use App\Enums\EstadoPago;
use App\Enums\EstadoPedido;
use App\Models\CorteCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Tienda;
use Carbon\CarbonImmutable;

// #123 (HU-27, T-70): corte de caja diario por tienda (§9.6).
// Cruza contra pagos: total vendido, entregados, no recogidos y reembolsado de un día de Mazatlán.
class CorteCajaService
{
    // Las fechas se guardan en UTC; el "día" del corte es el de Mazatlán
    public const ZONA_HORARIA = CapacidadService::ZONA_HORARIA;

    // Consolida el día de TODAS las tiendas. Idempotente: si ya existe el corte, lo actualiza.
    // Regresa cuántos cortes se escribieron.
    public function consolidarDia(string $fecha): int
    {
        $escritos = 0;
        Tienda::withoutGlobalScopes()->select('id')->orderBy('id')->each(function (Tienda $tienda) use ($fecha, &$escritos) {
            $this->consolidar($tienda->id, $fecha);
            $escritos++;
        });

        return $escritos;
    }

    // Calcula y guarda el corte de una tienda en un día (Y-m-d)
    public function consolidar(int $idTienda, string $fecha): CorteCaja
    {
        $cifras = $this->calcular($idTienda, $fecha);

        return CorteCaja::withoutGlobalScopes()->updateOrCreate(
            ['id_tienda' => $idTienda, 'fecha' => $fecha],
            $cifras + ['cerrado_en' => now()],
        );
    }

    // Las cuatro cifras del día, sin guardar nada (para el día en curso, #124)
    public function calcular(int $idTienda, string $fecha): array
    {
        [$desde, $hasta] = $this->rangoDelDia($fecha);

        $pagos = $this->pagosDeLaTienda($idTienda);

        // Vendido: cobros que pasaron ese día. Un pago devuelto sigue contando aquí y su devolución
        // va en monto_reembolsado, así neto = vendido - reembolsado cuadra aunque la devolución caiga otro día.
        $vendido = (clone $pagos)
            ->whereIn('estado', [EstadoPago::Pagado->value, EstadoPago::Reembolsado->value])
            ->whereBetween('creado_en', [$desde, $hasta])
            ->sum('monto');

        $reembolsado = (clone $pagos)
            ->where('estado', EstadoPago::Reembolsado->value)
            ->whereBetween('reembolsado_en', [$desde, $hasta])
            ->sum('monto');

        $pedidos = Pedido::withoutGlobalScopes()->where('id_tienda', $idTienda);

        return [
            'total_vendido' => number_format((float) $vendido, 2, '.', ''),
            'pedidos_entregados' => (clone $pedidos)
                ->where('estado', EstadoPedido::Entregado->value)
                ->whereBetween('entregado_en', [$desde, $hasta])
                ->count(),
            // Se cuenta el día en que venció su ventana de recogida
            'pedidos_no_recogidos' => (clone $pedidos)
                ->where('estado', EstadoPedido::NoRecogido->value)
                ->whereBetween('vence_en', [$desde, $hasta])
                ->count(),
            'monto_reembolsado' => number_format((float) $reembolsado, 2, '.', ''),
        ];
    }

    // Bitácora de pagos del día (cobros y devoluciones), lo más nuevo primero
    public function pagosDelDia(int $idTienda, string $fecha)
    {
        [$desde, $hasta] = $this->rangoDelDia($fecha);

        return $this->pagosDeLaTienda($idTienda)
            ->with(['pedido' => fn ($consulta) => $consulta->withoutGlobalScopes()->select('id', 'codigo_pedido')])
            ->where(fn ($q) => $q->whereBetween('creado_en', [$desde, $hasta])
                ->orWhereBetween('reembolsado_en', [$desde, $hasta]))
            ->whereIn('estado', [EstadoPago::Pagado->value, EstadoPago::Reembolsado->value])
            ->orderByDesc('creado_en')
            ->orderByDesc('id')
            ->get();
    }

    // Hoy en Mazatlán (Y-m-d)
    public function hoy(): string
    {
        return now(self::ZONA_HORARIA)->toDateString();
    }

    // Inicio y fin del día de Mazatlán, en UTC (como se guardan las fechas)
    public function rangoDelDia(string $fecha): array
    {
        $inicio = CarbonImmutable::parse($fecha, self::ZONA_HORARIA)->startOfDay();

        return [
            $inicio->utc()->toDateTimeString(),
            $inicio->endOfDay()->utc()->toDateTimeString(),
        ];
    }

    private function pagosDeLaTienda(int $idTienda)
    {
        return Pago::query()->whereIn('id_pedido', Pedido::withoutGlobalScopes()->select('id')->where('id_tienda', $idTienda));
    }
}
