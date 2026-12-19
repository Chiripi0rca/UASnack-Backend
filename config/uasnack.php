<?php

// Reglas de negocio de UASnack que se pueden ajustar desde el .env.
return [

    // #180: minutos que tiene el alumno para pagar su pedido. Después, pedidos:limpiar-pendientes lo cancela
    // y devuelve su stock y su cupo de cocina.
    'minutos_para_pagar' => (int) env('UASNACK_MINUTOS_PARA_PAGAR', 15),

    // #180: minutos que se espera el aviso de Stripe antes de que pagos:reconciliar le pregunte directo.
    'minutos_antes_de_reconciliar' => (int) env('UASNACK_MINUTOS_ANTES_DE_RECONCILIAR', 5),

    // #82: minutos que el pedido LISTO se guarda para el alumno (§8 E). Van en el push de "pedido listo";
    // al vencer, el pedido pasa a NO_RECOGIDO (HU-17).
    'minutos_para_recoger' => (int) env('UASNACK_MINUTOS_PARA_RECOGER', 15),

    // #117 (HU-17): escalera de faltas por no recoger (§8, capa 2). Con cuántas faltas empieza cada
    // consecuencia. La primera falta siempre es advertencia.
    // #126 (HU-32): son los valores por omisión; cada facultad tiene los suyos en reglas_facultad.
    'escalera' => [
        'faltas_ventana_reducida' => 2,   // ventana de recogida reducida en los siguientes pedidos
        'ventana_reducida_min' => 10,     // #126: minutos para recoger con la ventana reducida
        'faltas_bloqueo' => 3,            // no puede pedir durante dias_bloqueo
        'dias_bloqueo' => 7,
        'faltas_bloqueo_periodo' => 4,    // no puede pedir el resto del semestre
        'pedidos_para_caducar' => 10,     // se quita una falta por cada 10 pedidos recogidos
    ],

];
