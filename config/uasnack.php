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

];
