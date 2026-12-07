<?php

namespace App\Services\Notificaciones;

// #83: el texto de cada aviso al alumno (§6). Los {marcadores} se llenan con los datos del aviso.
final class Plantillas
{
    public const PEDIDO_PAGADO = 'pedido_pagado';

    public const PEDIDO_ACEPTADO = 'pedido_aceptado';

    public const PEDIDO_EN_PREPARACION = 'pedido_en_preparacion';

    public const PEDIDO_LISTO = 'pedido_listo';

    public const PEDIDO_RECHAZADO = 'pedido_rechazado';

    public const PEDIDO_CANCELADO = 'pedido_cancelado';

    private const TEXTOS = [
        self::PEDIDO_PAGADO => ['Pedido confirmado', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_ACEPTADO => ['La tienda aceptó tu pedido', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_EN_PREPARACION => ['Están preparando tu pedido', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_LISTO => ['Tu pedido está listo', 'Pasa por él a {tienda}, tienes {minutos} min. Folio {codigo_pedido}.'],
        self::PEDIDO_RECHAZADO => ['La tienda no pudo tomar tu pedido', 'Folio {codigo_pedido}. Te devolvimos el importe a tu tarjeta.'],
        self::PEDIDO_CANCELADO => ['Pedido cancelado', 'Folio {codigo_pedido}. Te devolvimos el importe a tu tarjeta.'],
    ];

    // [titulo, cuerpo] con los datos puestos. Una plantilla desconocida es un error del código, no del alumno.
    public static function texto(string $plantilla, array $datos): array
    {
        if (! isset(self::TEXTOS[$plantilla])) {
            throw new \InvalidArgumentException("No existe la plantilla de aviso {$plantilla}.");
        }

        $reemplazos = [];
        foreach ($datos as $clave => $valor) {
            $reemplazos['{'.$clave.'}'] = (string) $valor;
        }

        return array_map(fn (string $texto) => strtr($texto, $reemplazos), self::TEXTOS[$plantilla]);
    }
}
