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

    // #116 (HU-17)
    public const PEDIDO_NO_RECOGIDO = 'pedido_no_recogido';

    // #120 (HU-23)
    public const PEDIDO_ENTREGADO = 'pedido_entregado';

    private const TEXTOS = [
        self::PEDIDO_PAGADO => ['Pedido confirmado', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_ACEPTADO => ['La tienda aceptó tu pedido', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_EN_PREPARACION => ['Están preparando tu pedido', 'Folio {codigo_pedido} en {tienda}.'],
        self::PEDIDO_LISTO => ['Tu pedido está listo', 'Pasa por él a {tienda}, tienes {minutos} min. Folio {codigo_pedido}.'],
        self::PEDIDO_RECHAZADO => ['La tienda no pudo tomar tu pedido', 'Folio {codigo_pedido}. Te devolvimos el importe a tu tarjeta.'],
        self::PEDIDO_CANCELADO => ['Pedido cancelado', 'Folio {codigo_pedido}. Te devolvimos el importe a tu tarjeta.'],
        self::PEDIDO_ENTREGADO => ['¡Gracias por tu compra!', 'Recogiste tu pedido {codigo_pedido} en {tienda}.'],
        self::PEDIDO_NO_RECOGIDO => ['No recogiste tu pedido', 'Folio {codigo_pedido} en {tienda}. Se registró una falta: {consecuencia}'],
    ];

    // #116: la consecuencia de una falta, en palabras del alumno (§8, capa 2)
    private const FALTAS = [
        'advertencia' => 'por ahora es solo una advertencia.',
        'ventana_reducida' => 'en tus siguientes pedidos tendrás menos tiempo para recoger.',
        'bloqueo_temporal' => 'no podrás pedir durante unos días.',
        'bloqueo_periodo' => 'no podrás pedir el resto del semestre.',
    ];

    public static function textoDeFalta(string $penalizacion): string
    {
        return self::FALTAS[$penalizacion] ?? 'revisa tu perfil.';
    }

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
