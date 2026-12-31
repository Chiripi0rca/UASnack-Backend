<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CapacidadController;
use App\Http\Controllers\Api\V1\CatalogoController;
use App\Http\Controllers\Api\V1\ColaPedidosController;
use App\Http\Controllers\Api\V1\CorteCajaController;
use App\Http\Controllers\Api\V1\DescuentoController;
use App\Http\Controllers\Api\V1\FacultadController;
use App\Http\Controllers\Api\V1\EsperaController;
use App\Http\Controllers\Api\V1\EntregaController;
use App\Http\Controllers\Api\V1\FranjaController;
use App\Http\Controllers\Api\V1\PagoController;
use App\Http\Controllers\Api\V1\PedidoController;
use App\Http\Controllers\Api\V1\ReglasController;
use App\Http\Controllers\Api\V1\RepetirPedidoController;
use App\Http\Controllers\Api\V1\ReputacionController;
use App\Http\Controllers\Api\V1\StripeWebhookController;
use App\Http\Controllers\Api\V1\TiendaController;
use App\Http\Controllers\Api\V1\TiendaAdminController;
use App\Http\Controllers\Api\V1\ProductoPanelController;
use Illuminate\Support\Facades\Route;
// Las rutas van agrupadas por bloque. Cada tarea agrega sus rutas
// SOLO dentro de su bloque, así dos ramas que tocan este archivo no chocan en git.


// Público y autenticación

Route::get('/facultades', [FacultadController::class, 'obtenerFacultades']);

// Registro: máximo 5 peticiones por minuto (#232). Cada registro manda un correo,
// así que sin límite cualquiera podría usarlo para llenar buzones o el SMTP.
Route::post('/auth/registro', [AuthController::class, 'registro'])
    ->middleware('throttle:5,1');

// Login: máximo 5 peticiones por minuto.
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

// Logout: requiere un token válido de Sanctum.
Route::post('/auth/logout', [AuthController::class, 'logout'])
    ->middleware('auth:sanctum');

// #84 (HU-13): registra el token de FCM del dispositivo para mandarle push. Responde 204.
Route::post('/auth/dispositivos', [AuthController::class, 'registrarDispositivo'])
    ->middleware(['auth:sanctum', 'throttle:20,1']);

// Verificar correo.
Route::post('/auth/verificar', [AuthController::class, 'verificar'])
    ->middleware('throttle:10,1');

// Reenviar código de verificación.
Route::post('/auth/reenviar-codigo', [AuthController::class, 'reenviarCodigo'])
    ->middleware('throttle:3,1');

// HU-33: recuperar y cambiar la contraseña. Las tres responden 204.
// Olvidé: manda el código de 6 dígitos. Responde 204 exista o no el correo.
Route::post('/auth/olvide-password', [AuthController::class, 'olvidePassword'])
    ->middleware('throttle:3,1');

// Restablecer: correo + código + password nueva. Cierra todas las sesiones del usuario.
Route::post('/auth/restablecer-password', [AuthController::class, 'restablecerPassword'])
    ->middleware('throttle:10,1');

// Cambiar: password actual + password nueva, con sesión. Cierra las demás sesiones.
Route::post('/auth/cambiar-password', [AuthController::class, 'cambiarPassword'])
    ->middleware(['auth:sanctum', 'throttle:5,1']);


// Alumno: catálogo. Requiere sesión.

Route::middleware('auth:sanctum')->group(function () {
    // #46: GET /tiendas, GET /tiendas/{id}/productos
    // y GET /productos/{id}

    Route::get('/tiendas', [TiendaController::class, 'obtenerTiendas']);

    Route::get(
        '/tiendas/{id}/productos',
        [CatalogoController::class, 'productos']
    )->whereNumber('id');

    Route::get(
        '/productos/{id}',
        [CatalogoController::class, 'detalleProducto']
    )->whereNumber('id');
});


// Alumno: franjas y espera. Requiere sesión. Sprint 03.
// Las dos reciben ?minutos= (minutos de cocina del carrito) y responden con la forma
// acordada en el documento de turnos del Sprint 03.

Route::middleware('auth:sanctum')->group(function () {
    // #53: GET /tiendas/{id}/franjas?minutos=18&limite=8
    //   { datos: [{ fecha, inicio, fin, minutos_restantes, disponible, descuento }], meta: { total } }
    Route::get(
        '/tiendas/{id}/franjas',
        [FranjaController::class, 'franjas']
    )->whereNumber('id');

    // #57 GET /tiendas/{id}/espera?minutos=18
    //   { datos: { min, max, saturada, pedidos_en_cocina, voy_saliendo_disponible } }
     Route::get(
        '/tiendas/{id}/espera',
        [EsperaController::class, 'espera']
    )->whereNumber('id');
});


// Alumno: pedidos. Requiere sesión y correo verificado.

Route::middleware(['auth:sanctum', 'correo.verificado'])->group(function () {
    // #148 (José Ángel): POST /pedidos con el header Idempotency-Key. La forma del JSON está en el
    // documento de turnos del Sprint 04.
    // "idempotencia" (#74) exige el header con un UUID y lo deja en $request->attributes->get('clave_idempotencia').
    Route::post('/pedidos', [PedidoController::class, 'crear'])
        ->middleware(['idempotencia', 'throttle:10,1']);

    // #79 (César): GET /pedidos/{codigo}, el pedido para la pantalla de Seguimiento (HU-12).
    // #129 (José Ángel): carrito armado con el último pedido, sin crearlo (HU-18)
    Route::get('/pedidos/ultimo/repetir', [RepetirPedidoController::class, 'mostrar']);

    Route::get('/pedidos/{codigo}', [PedidoController::class, 'mostrar']);

    // #91 (Ricardo): POST /pedidos/{codigo}/llegue, el aviso "ya llegué" (HU-15).
    Route::post('/pedidos/{codigo}/llegue', [PedidoController::class, 'llegue'])
        ->middleware('throttle:10,1');

    // #87 (César): GET /pedidos/{codigo}/retiro, PIN y QR con el pedido LISTO (HU-14).
    Route::get('/pedidos/{codigo}/retiro', [PedidoController::class, 'retiro'])
        ->middleware('throttle:30,1');

    // #95 (José Ángel): POST /pedidos/{codigo}/cancelar, antes de que la tienda acepte (HU-16).
    // #134 (César): POST /pedidos/{codigo}/calificar, 1 a 5 estrellas después de recogerlo (HU-19).
    Route::post('/pedidos/{codigo}/calificar', [PedidoController::class, 'calificar'])
        ->middleware('throttle:10,1');

    Route::post('/pedidos/{codigo}/cancelar', [PedidoController::class, 'cancelar'])
        ->middleware('throttle:10,1');
});


// Alumno: reputación. Requiere sesión. Sprint 06.

Route::middleware('auth:sanctum')->group(function () {
    // #117 (César): faltas, consecuencia y qué pedido originó cada una (HU-17, tarjeta del Perfil).
    Route::get('/reputacion', [ReputacionController::class, 'mostrar']);
});


// Alumno: pagos. Requiere sesión. Sprint 04.

Route::middleware('auth:sanctum')->group(function () {
    // #69 (Alfredo): pagos y reembolsos del alumno.
    Route::get('/pagos', [PagoController::class, 'historial']);

    // #188 (Alfredo): tarjetas guardadas.
    // Cuando llega GET /api/v1/pagos/metodos, Laravel llama al método "metodos" de PagoController.
    // Está dentro del grupo con auth:sanctum: sin token responde 401 sin entrar al controlador.
Route::get('/pagos/metodos', [PagoController::class, 'metodos']);


    // #65 (Alfredo): guardar una tarjeta (regresa client_secret) y quitarla (204).
    // Guardar: máximo 10 por minuto, porque cada una crea cosas en Stripe.
    Route::post('/pagos/metodos', [PagoController::class, 'agregarMetodo'])
        ->middleware('throttle:10,1');
    Route::delete('/pagos/metodos/{id}', [PagoController::class, 'eliminarMetodo']);
});


// Avisos de Stripe. Sin sesión: lo que lo protege es la firma. Sprint 04.

// #146 crea la ruta y verifica la firma. #62 le agrega los eventos de pago.
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'recibir']);


// Panel de tienda (encargado). Prefijo /tienda.

Route::prefix('tienda')
    ->middleware(['auth:sanctum', 'rol:encargado_tienda', 'tenant'])
    ->group(function () {
       Route::get('/productos', [ProductoPanelController::class, 'obtenerProductos']);
        Route::post('/productos', [ProductoPanelController::class, 'crearProducto']);
        Route::patch('/productos/{id}', [ProductoPanelController::class, 'actualizarProducto'])
            ->whereNumber('id');
        Route::patch('/productos/{id}/stock', [ProductoPanelController::class, 'actualizarStock'])
            ->whereNumber('id');

        // #238: subir la foto de un producto. Llega como multipart/form-data con el campo "foto".
        Route::post('/productos/{id}/foto', [ProductoPanelController::class, 'subirFoto'])
            ->whereNumber('id');

        // #106: capacidad por franja. Se guarda en minutos de cocina; el dueño la ve y la captura en piezas.
        Route::get('/capacidad', [CapacidadController::class, 'obtenerCapacidad']);
        Route::put('/capacidad', [CapacidadController::class, 'actualizarCapacidad']);

        // #109: alta de la cuenta bancaria en Stripe y su estado ("Configura tus pagos", #147).
        // Onboarding: máximo 10 por minuto, porque cada uno llama a la API de Stripe.
        Route::post('/pagos/onboarding', [PagoController::class, 'onboarding'])
            ->middleware('throttle:10,1');
        Route::get('/pagos/estado', [PagoController::class, 'estadoCuenta']);

        // #112 (Ricardo): Cola de pedidos (HU-21) y rechazo con motivo (HU-22).
        Route::get('/pedidos', [ColaPedidosController::class, 'index']);
        Route::post('/pedidos/{codigo}/aceptar', [ColaPedidosController::class, 'aceptar']);
        Route::post('/pedidos/{codigo}/preparar', [ColaPedidosController::class, 'preparar']);
        Route::post('/pedidos/{codigo}/listo', [ColaPedidosController::class, 'listo']);
        Route::post('/pedidos/{codigo}/rechazar', [ColaPedidosController::class, 'rechazar']);

        // #121 (José Ángel): rail de entrega, valida el QR o el PIN y entrega (HU-23).
        // 30 por minuto: sobra para un mostrador y frena a quien quiera probar PINs (§13.4).
        Route::post('/entregas/validar', [EntregaController::class, 'validar'])
            ->middleware('throttle:30,1');

        // #124 (HU-27): corte de caja del día (o de ?fecha=AAAA-MM-DD)
        Route::get('/corte', [CorteCajaController::class, 'mostrar']);

        // #138 (HU-20): descuentos en franja valle de la tienda
        Route::get('/descuentos', [DescuentoController::class, 'index']);
        Route::put('/descuentos', [DescuentoController::class, 'actualizar']);
    });


// Panel de administración. Prefijo /admin.
// "rol" y "tenant" todavía son esqueletos (los completa la tarea 162): ya puedes agregar tus rutas,
// pero mientras la tarea 162 no esté en dev no se revisa el rol. Nada de esto llega a main sin la tarea 162.


Route::prefix('admin')
    ->middleware(['auth:sanctum', 'rol:administrador', 'tenant'])
    ->group(function () {
        // HU-31: Asignar o cambiar el encargado de una tienda.
        Route::patch(
            '/tiendas/{id}/encargado',
            [TiendaAdminController::class, 'asignarEncargado']
        )->whereNumber('id');

        // #102: GET/POST/PATCH /admin/tiendas
        Route::get(
            '/tiendas',
            [TiendaAdminController::class, 'obtenerTiendas']
        );

        Route::post(
            '/tiendas',
            [TiendaAdminController::class, 'crearTienda']
        );

        Route::patch(
            '/tiendas/{id}',
            [TiendaAdminController::class, 'actualizarTienda']
        )->whereNumber('id');

        // #104: encargados de la facultad, y búsqueda por correo antes de asignar
        Route::get(
            '/encargados',
            [TiendaAdminController::class, 'obtenerEncargados']
        );

        Route::get(
            '/usuarios/buscar',
            [TiendaAdminController::class, 'buscarUsuario']
        );

        // #127 (César): reglas de la facultad, escalera de penalización y ventana (HU-32).
        Route::get('/reglas', [ReglasController::class, 'mostrar']);
        Route::put('/reglas', [ReglasController::class, 'actualizar']);
    });


Route::get('/auth/yo', [AuthController::class, 'yo'])
    ->middleware('auth:sanctum');

