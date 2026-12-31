<?php

namespace App\Services;

use App\Enums\EstadoPedido;
use App\Enums\EstadoProducto;
use App\Exceptions\ErrorNegocio;
use App\Models\DetallePedido;
use App\Models\OpcionProducto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Usuario;

// #129 (HU-18, T-88): "repetir mi último pedido". Toma las líneas del pedido más reciente del alumno
// y arma un carrito nuevo, SIN crear el pedido: el alumno todavía elige hora y paga.
// - CA-02: el precio es el de ahora (CatalogoService::calcularTotal), no el que pagó la vez pasada.
// - CA-03: cada línea dice si se puede pedir hoy; las que no, traen el motivo para avisar antes de confirmar.
class RepetirPedidoService
{
    // Pedidos que nunca se pagaron no cuentan como "lo que pedí"
    private const NO_CUENTAN = [EstadoPedido::PendientePago, EstadoPedido::CanceladoSinPago];

    public function __construct(private CatalogoService $catalogo)
    {
    }

    // $idTienda: el último pedido en esa tienda; null = el último en cualquier tienda.
    // 404 SIN_PEDIDOS si no tiene ninguno (la app no muestra el bloque).
    public function carritoDelUltimo(Usuario $usuario, ?int $idTienda = null): array
    {
        $pedido = Pedido::withoutGlobalScopes()
            ->where('id_usuario', $usuario->id)
            ->whereNotIn('estado', array_map(fn (EstadoPedido $e) => $e->value, self::NO_CUENTAN))
            ->when($idTienda, fn ($q) => $q->where('id_tienda', $idTienda))
            ->with(['tienda', 'detalle'])
            ->latest('id')
            ->first();

        if (! $pedido) {
            throw new ErrorNegocio('SIN_PEDIDOS', 'Todavía no tienes pedidos para repetir.', 404);
        }

        $productos = Producto::withoutGlobalScopes()
            ->with('opciones')
            ->whereIn('id', $pedido->detalle->pluck('id_producto'))
            ->get()
            ->keyBy('id');

        $lineas = $pedido->detalle->map(fn (DetallePedido $d) => $this->revisarLinea($d, $productos->get($d->id_producto), $pedido))->all();
        $disponibles = array_values(array_filter($lineas, fn (array $l) => $l['disponible']));

        // CA-02: precios de hoy, calculados por el servidor (sin franja: el descuento sale al elegir hora)
        $total = 0.0;
        if ($disponibles !== [] && $pedido->tienda?->activa) {
            $calculo = $this->catalogo->calcularTotal(array_map(fn (array $l) => [
                'id_producto' => $l['id_producto'],
                'cantidad' => $l['cantidad'],
                'extras' => array_column($l['extras'], 'id'),
                'quitables' => array_column($l['quitables'], 'id'),
            ], $disponibles));

            $total = $calculo['total'];
            foreach ($calculo['lineas'] as $i => $precio) {
                $disponibles[$i]['precio_unitario'] = $precio['precio_unitario'];
                $disponibles[$i]['subtotal'] = $precio['subtotal'];
            }
            // regresa los precios a su lugar en la lista completa
            $k = 0;
            foreach ($lineas as $j => $l) {
                if ($l['disponible']) {
                    $lineas[$j] = $disponibles[$k++];
                }
            }
        }

        $tiendaAbierta = (bool) $pedido->tienda?->activa;
        if (! $tiendaAbierta) {
            foreach ($lineas as $j => $l) {
                $lineas[$j]['disponible'] = false;
                $lineas[$j]['aviso'] = 'La tienda ya no está recibiendo pedidos.';
            }
        }

        return [
            'codigo_pedido' => $pedido->codigo_pedido,
            'pedido_el' => $pedido->creado_en?->toIso8601String(),
            'tienda' => ['id' => $pedido->id_tienda, 'nombre' => $pedido->tienda?->nombre, 'activa' => $tiendaAbierta],
            'lineas' => $lineas,
            'total' => number_format($tiendaAbierta ? $total : 0, 2, '.', ''),
            'todo_disponible' => $tiendaAbierta && count(array_filter($lineas, fn (array $l) => ! $l['disponible'] || $l['aviso'])) === 0,
        ];
    }

    // Una línea del pedido viejo, revisada contra el catálogo de hoy
    private function revisarLinea(DetallePedido $detalle, ?Producto $producto, Pedido $pedido): array
    {
        $linea = [
            'id_producto' => $detalle->id_producto,
            'producto' => $producto?->nombre ?? 'Producto',
            'cantidad' => (int) $detalle->cantidad,
            'extras' => [],
            'quitables' => [],
            'precio_unitario' => null,
            'subtotal' => null,
            'disponible' => false,
            'aviso' => null,
        ];

        if (! $producto || (int) $producto->id_tienda !== (int) $pedido->id_tienda) {
            return ['aviso' => 'Este producto ya no está en el menú.'] + $linea;
        }

        $estado = $producto->estado_producto instanceof \BackedEnum ? $producto->estado_producto->value : (string) $producto->estado_producto;
        if ($estado === EstadoProducto::Agotado->value || (int) $producto->stock_hoy === 0) {
            return ['aviso' => 'Hoy está agotado.'] + $linea;
        }

        $avisos = [];

        // si quedan menos de los que pidió, se ajusta a lo que hay
        if ((int) $producto->stock_hoy < $linea['cantidad']) {
            $linea['cantidad'] = (int) $producto->stock_hoy;
            $avisos[] = "Solo quedan {$producto->stock_hoy}.";
        }

        // extras y quitables que ya no se ofrecen se quitan de la línea, avisando
        foreach (['extras' => OpcionProducto::EXTRA, 'quitables' => OpcionProducto::QUITABLE] as $campo => $tipo) {
            foreach ((array) $detalle->{$campo} as $opcion) {
                $vigente = $producto->opciones->first(fn (OpcionProducto $o) => $o->tipo === $tipo && (string) $o->id === (string) ($opcion['id'] ?? ''));
                if ($vigente) {
                    $linea[$campo][] = $campo === 'extras'
                        ? ['id' => (string) $vigente->id, 'nombre' => $vigente->nombre, 'precio' => (float) $vigente->precio]
                        : ['id' => (string) $vigente->id, 'nombre' => $vigente->nombre];
                } else {
                    $avisos[] = 'Ya no se ofrece "'.($opcion['nombre'] ?? 'una opción').'".';
                }
            }
        }

        $linea['disponible'] = true;
        $linea['aviso'] = $avisos ? implode(' ', $avisos) : null;

        return $linea;
    }
}
