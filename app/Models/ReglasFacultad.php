<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// #126 (HU-32): reglas de una facultad. Solo el administrador las cambia (#127).
class ReglasFacultad extends Model
{
    protected $table = 'reglas_facultad';

    public $timestamps = false;

    // Lo que el administrador puede editar (#127). id_facultad y actualizado_* los pone el servidor.
    public const EDITABLES = [
        'ventana_recogida_min',
        'ventana_reducida_min',
        'faltas_ventana_reducida',
        'faltas_bloqueo',
        'dias_bloqueo',
        'faltas_bloqueo_periodo',
        'pedidos_para_caducar',
        'horario_apertura',
        'horario_cierre',
        'duracion_franja_min',
    ];

    protected $fillable = self::EDITABLES;

    protected $casts = [
        'ventana_recogida_min' => 'integer',
        'ventana_reducida_min' => 'integer',
        'faltas_ventana_reducida' => 'integer',
        'faltas_bloqueo' => 'integer',
        'dias_bloqueo' => 'integer',
        'faltas_bloqueo_periodo' => 'integer',
        'pedidos_para_caducar' => 'integer',
        'duracion_franja_min' => 'integer',
        'actualizado_en' => 'datetime',
    ];

    // Las reglas de la facultad. Si el administrador nunca las guardó, las de config/uasnack.php
    // (sin guardarlas: se guardan hasta el primer PUT).
    public static function deFacultad(?int $idFacultad): self
    {
        $reglas = $idFacultad ? self::where('id_facultad', $idFacultad)->first() : null;
        if ($reglas) {
            return $reglas;
        }

        $escalera = config('uasnack.escalera');
        $nuevas = new self([
            'ventana_recogida_min' => (int) config('uasnack.minutos_para_recoger'),
            'ventana_reducida_min' => (int) $escalera['ventana_reducida_min'],
            'faltas_ventana_reducida' => $escalera['faltas_ventana_reducida'],
            'faltas_bloqueo' => $escalera['faltas_bloqueo'],
            'dias_bloqueo' => $escalera['dias_bloqueo'],
            'faltas_bloqueo_periodo' => $escalera['faltas_bloqueo_periodo'],
            'pedidos_para_caducar' => $escalera['pedidos_para_caducar'],
            'horario_apertura' => '07:00',
            'horario_cierre' => '19:00',
            'duracion_franja_min' => 10,
        ]);
        $nuevas->id_facultad = $idFacultad;

        return $nuevas;
    }
}
