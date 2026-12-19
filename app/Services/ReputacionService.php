<?php

namespace App\Services;

use App\Enums\EstadoPedido;
use App\Exceptions\ErrorNegocio;
use App\Models\IncidenciaNoshow;
use App\Models\Pedido;
use App\Models\ReglasFacultad;
use App\Models\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Reputación del alumno: faltas por no recoger y sus consecuencias (§8, capa 2).
//   registrarFalta, caducarFaltas, estado → #117 (César) ✓
//   puedePedir, validarQuePuedePedir, minutosParaRecoger; escalera desde reglas_facultad → #126 (Ricardo) ✓
//
// La escalera (cuántas faltas llevan a qué) sale de escalera(). Con cada falta se guarda la
// consecuencia que le tocó en ese momento: si las reglas cambian después, no se recalcula hacia atrás.
//
// Las faltas cuentan por semestre: enero–junio y julio–diciembre. Al empezar uno nuevo, las del
// anterior dejan de contar solas, sin ningún proceso que las borre.
class ReputacionService
{
    // #117: el pedido no se recogió. Guarda la falta con su consecuencia y reinicia la cuenta para caducar.
    // Un mismo pedido nunca cuenta dos veces. Regresa la falta.
    public function registrarFalta(Pedido $pedido): IncidenciaNoshow
    {
        return DB::transaction(function () use ($pedido) {
            $usuario = Usuario::lockForUpdate()->findOrFail($pedido->id_usuario);

            $existente = IncidenciaNoshow::where('id_pedido', $pedido->id)->first();
            if ($existente) {
                return $existente;
            }

            $faltas = $this->faltasActivas($usuario)->count() + 1;
            [$penalizacion, $hasta] = $this->consecuencia($usuario, $faltas);

            $falta = IncidenciaNoshow::create([
                'id_usuario' => $usuario->id,
                'id_pedido' => $pedido->id,
                'tipo' => 'no_recogido',
                'penalizacion_aplicada' => $penalizacion,
                'bloqueado_hasta' => $hasta,
                'fecha' => now(),
            ]);

            // los pedidos recogidos para quitar una falta se cuentan desde la última falta
            $usuario->entregas_para_caducar = 0;
            $usuario->save();

            return $falta;
        });
    }

    // #117: se llama con cada pedido ENTREGADO (#120). Cada N pedidos recogidos se quita la falta más
    // vieja (CA-02, N = 10). Sin faltas no hay nada que contar.
    public function caducarFaltas(Usuario $usuario): void
    {
        DB::transaction(function () use ($usuario) {
            $usuario = Usuario::lockForUpdate()->findOrFail($usuario->id);
            $activas = $this->faltasActivas($usuario);

            if ($activas->isEmpty()) {
                return;
            }

            $usuario->entregas_para_caducar++;
            if ($usuario->entregas_para_caducar >= $this->escalera($usuario)['pedidos_para_caducar']) {
                $activas->last()->update(['caducada_en' => now()]);
                $usuario->entregas_para_caducar = 0;
            }
            $usuario->save();
        });
    }

    // Faltas que cuentan hoy: del semestre en curso y sin caducar. La más reciente primero.
    public function faltasActivas(Usuario $usuario): Collection
    {
        return IncidenciaNoshow::where('id_usuario', $usuario->id)
            ->whereNull('caducada_en')
            ->where('fecha', '>=', $this->inicioDelSemestre())
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();
    }

    // Hasta cuándo no puede pedir, o null si no está bloqueado.
    public function bloqueadoHasta(Usuario $usuario): ?Carbon
    {
        $hasta = $this->faltasActivas($usuario)->pluck('bloqueado_hasta')->filter()->max();

        return $hasta && $hasta->isFuture() ? $hasta : null;
    }

    // #117 (HU-17): lo que ve el alumno en su Perfil (GET /reputacion).
    //   nivel: sin_faltas (verde) | con_faltas (ámbar) | bloqueado (rojo), Anexo C.1 pantalla 16
    public function estado(Usuario $usuario): array
    {
        $faltas = $this->faltasActivas($usuario)->load('pedido.tienda');
        $bloqueadoHasta = $this->bloqueadoHasta($usuario);
        $paraCaducar = $this->escalera($usuario)['pedidos_para_caducar'];

        return [
            'faltas' => $faltas->count(),
            'pedidos_cumplidos' => Pedido::where('id_usuario', $usuario->id)
                ->where('estado', EstadoPedido::Entregado)
                ->where('entregado_en', '>=', $this->inicioDelSemestre())
                ->count(),
            'nivel' => $bloqueadoHasta ? 'bloqueado' : ($faltas->isEmpty() ? 'sin_faltas' : 'con_faltas'),
            'bloqueado_hasta' => $bloqueadoHasta?->toIso8601String(),
            // cuántos pedidos recogidos le faltan para que se le quite una falta
            'pedidos_para_quitar_falta' => $faltas->isEmpty() ? null : max(0, $paraCaducar - (int) $usuario->entregas_para_caducar),
            // CA-01: qué pedido originó cada falta
            'incidencias' => $faltas->map(fn (IncidenciaNoshow $f) => [
                'codigo_pedido' => $f->pedido->codigo_pedido,
                'tienda' => $f->pedido->tienda->nombre,
                'fecha' => $f->fecha->toIso8601String(),
                'penalizacion' => $f->penalizacion_aplicada,
                'bloqueado_hasta' => $f->bloqueado_hasta?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    // #126 (HU-32): la escalera de bloqueo. Puede pedir si ninguna falta activa lo tiene bloqueado.
    public function puedePedir(Usuario $usuario): bool
    {
        return $this->bloqueadoHasta($usuario) === null;
    }

    // #126: lo mismo, pero como error para PedidoService::crear: 403 USUARIO_BLOQUEADO con la fecha.
    public function validarQuePuedePedir(Usuario $usuario): void
    {
        $hasta = $this->bloqueadoHasta($usuario);
        if ($hasta) {
            $fecha = $hasta->setTimezone(CapacidadService::ZONA_HORARIA)->format('d/m/Y');
            throw new ErrorNegocio('USUARIO_BLOQUEADO', "Por faltas acumuladas no puedes pedir hasta el {$fecha}.", 403);
        }
    }

    // #126: minutos que se le guarda un pedido LISTO a este alumno (§8 E). Con las faltas de la
    // ventana reducida, menos. Se calcula al pasar a LISTO (#86) y queda fijo en vence_en.
    public function minutosParaRecoger(Usuario $usuario): int
    {
        $reglas = ReglasFacultad::deFacultad($usuario->id_facultad);

        return $this->faltasActivas($usuario)->count() >= $reglas->faltas_ventana_reducida
            ? $reglas->ventana_reducida_min
            : $reglas->ventana_recogida_min;
    }

    // La escalera de §8: con cuántas faltas empieza cada consecuencia. #126: la de la facultad del alumno,
    // como esté HOY. Una falta guarda su consecuencia al registrarse, así que un cambio de reglas solo
    // aplica hacia adelante (HU-32, CA-02).
    public function escalera(Usuario $usuario): array
    {
        return ReglasFacultad::deFacultad($usuario->id_facultad)->only([
            'faltas_ventana_reducida', 'faltas_bloqueo', 'dias_bloqueo', 'faltas_bloqueo_periodo', 'pedidos_para_caducar',
        ]);
    }

    // La consecuencia de llegar a $faltas faltas, y hasta cuándo bloquea (null si no bloquea).
    private function consecuencia(Usuario $usuario, int $faltas): array
    {
        $escalera = $this->escalera($usuario);

        return match (true) {
            $faltas >= $escalera['faltas_bloqueo_periodo'] => [IncidenciaNoshow::BLOQUEO_PERIODO, $this->finDelSemestre()],
            $faltas >= $escalera['faltas_bloqueo'] => [IncidenciaNoshow::BLOQUEO_TEMPORAL, now()->addDays($escalera['dias_bloqueo'])],
            $faltas >= $escalera['faltas_ventana_reducida'] => [IncidenciaNoshow::VENTANA_REDUCIDA, null],
            default => [IncidenciaNoshow::ADVERTENCIA, null],
        };
    }

    // Semestres: enero–junio y julio–diciembre, en la hora de la tienda.
    private function inicioDelSemestre(): Carbon
    {
        $hoy = now(CapacidadService::ZONA_HORARIA);

        return $hoy->copy()->setDate($hoy->year, $hoy->month <= 6 ? 1 : 7, 1)->startOfDay()->utc();
    }

    private function finDelSemestre(): Carbon
    {
        return $this->inicioDelSemestre()->setTimezone(CapacidadService::ZONA_HORARIA)->addMonths(6)->subSecond()->utc();
    }
}
