<?php

namespace App\Services;

use App\Models\DetallePago;
use App\Models\DetalleVenta;
use App\Models\DetalleVentaLote;
use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Models\Venta;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VentaConfirmacionService
{
    public function __construct(private readonly VentaPagoService $pagos, private readonly ClienteVentaService $clientes,
        private readonly VentaConsultaService $consulta, private readonly ImporteCompraService $importes,
        private readonly ConversionPresentacionService $conversiones, private readonly InventarioMatrizService $matriz,
        private readonly InventarioFifoService $lotes, private readonly InventarioMovimientoService $movimientos) {}

    public function confirmar(array $datos, User $actor): Venta
    {
        if (! $actor->puedeOperarVentas()) {
            throw new AuthorizationException;
        }
        $carrito = $this->normalizarDetalles($datos['detalles'] ?? []);
        $pagos = $this->pagos->normalizar($datos['pagos'] ?? []);
        $clienteId = isset($datos['id_cliente']) && $datos['id_cliente'] !== '' ? $this->conversiones->entero($datos['id_cliente'], 'id_cliente') : null;
        $numero = trim($datos['nro_comprobante'] ?? '');
        if ($numero === '' || mb_strlen($numero) > 255) {
            throw ValidationException::withMessages(['nro_comprobante' => 'Introduce un comprobante completo de hasta 255 caracteres.']);
        }
        $db = (new Venta)->getConnection();

        return $db->transaction(function () use ($actor, $carrito, $pagos, $clienteId, $numero, $db): Venta {
            $actor = User::query()->lockForUpdate()->find($actor->getKey());
            if ($actor === null || ! $actor->puedeOperarVentas()) {
                throw new AuthorizationException;
            }
            $catalogo = $this->bloquearCatalogo();
            $previa = Venta::query()->where('nro_comprobante', $numero)->lockForUpdate()->first();
            if ($previa !== null) {
                if (! $this->coincide($previa, $numero, $carrito, $pagos, $clienteId, $actor)) {
                    throw ValidationException::withMessages(['nro_comprobante' => 'Este comprobante ya corresponde a otra venta. No se vuelve a descontar inventario ni a registrar pagos.']);
                }
                $this->cuadrar($previa);

                return $previa;
            }
            $cliente = $this->clientes->resolver($clienteId);
            $unidadesPrevias = UnidadComercial::query()->whereIn('id_unidad_comercial', array_keys($carrito))->get()->keyBy('id_unidad_comercial');
            $productos = Producto::query()->whereIn('id_producto', $unidadesPrevias->pluck('id_producto')->unique()->all())
                ->orderBy('id_producto')->lockForUpdate()->get()->keyBy('id_producto');
            foreach ($productos as $producto) {
                $this->matriz->verificarCompleta($producto, true);
            }
            $lineas = [];
            foreach ($carrito as $id => $fila) {
                $preliminar = $unidadesPrevias->get($id);
                $producto = $preliminar === null ? null : $productos->get($preliminar->id_producto);
                $unidad = $producto?->unidadesComerciales->firstWhere('id_unidad_comercial', $id);
                if ($unidad === null) {
                    throw ValidationException::withMessages(['presentacion' => 'La presentación seleccionada no existe.']);
                }
                $this->consulta->validarPresentacion($producto, $unidad);
                $precio = $this->importes->importe($unidad->precio_venta, 'precio_unitario');
                if ($precio !== $fila['precio_esperado']) {
                    throw ValidationException::withMessages(['precio_unitario' => 'El precio cambió. Actualiza el carrito y revisa el total antes de confirmar.']);
                }
                $this->conversiones->cantidadBase($fila['cantidad'], $unidad->factor_conversion_base);
                $lineas[$id] = ['unidad' => $unidad, 'producto' => $producto, 'cantidad' => $fila['cantidad'], 'precio_unitario' => $precio,
                    'subtotal' => $this->importes->subtotal($fila['cantidad'], $precio)];
            }
            $total = $this->importes->total(array_column($lineas, 'subtotal'));
            if ($total === '0.0000') {
                throw ValidationException::withMessages(['detalles' => 'El total de venta debe ser positivo.']);
            }
            $pagos = $this->pagos->validar(array_values($pagos), $total, $catalogo);
            $fecha = CarbonImmutable::now('America/La_Paz');
            $venta = new Venta;
            $venta->setConnection($db->getName());
            foreach (['fecha' => $fecha->toDateString(), 'hora' => $fecha->format('H:i:s'), 'monto_total' => $total, 'nro_comprobante' => $numero,
                'estado' => 'BORRADOR', 'id_usuario' => $actor->getKey(), 'id_cliente' => $cliente->getKey()] as $campo => $valor) {
                $venta->{$campo} = $valor;
            }
            if (! $venta->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo registrar la venta.']);
            }
            foreach ($lineas as $id => $fila) {
                $detalle = new DetalleVenta;
                $detalle->setConnection($db->getName());
                foreach (['id_venta' => $venta->getKey(), 'id_unidad_comercial' => $id, 'cantidad' => $fila['cantidad'],
                    'precio_unitario' => $fila['precio_unitario'], 'subtotal' => $fila['subtotal']] as $campo => $valor) {
                    $detalle->{$campo} = $valor;
                }
                if (! $detalle->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo registrar el detalle.']);
                }
                $lineas[$id]['detalle'] = $detalle;
            }
            $aperturaIndice = 0;
            foreach ($productos as $producto) {
                $porProducto = array_filter($lineas, static fn (array $f): bool => (string) $f['producto']->getKey() === (string) $producto->getKey());
                $ordenadas = $this->ordenarPresentaciones($porProducto, $producto);
                $plan = $this->lotes->planificarVenta($producto, array_map(static fn (array $f): array => ['id_unidad_comercial' => (string) $f['unidad']->getKey(), 'cantidad' => $f['cantidad']], $ordenadas), $this->consulta->aperturasPermitidas($producto));
                foreach ($plan['aperturas'] as $apertura) {
                    $this->movimientos->apertura($producto->getKey(), $apertura + ['clave_operacion' => 'VENTA:'.$venta->getKey().':APERTURA:'.(++$aperturaIndice),
                        'motivo' => 'Presentación necesaria para la venta '.$numero, 'observacion' => null], $actor, $venta);
                }
                foreach ($plan['asignaciones'] as $id => $asignaciones) {
                    foreach ($asignaciones as $asignacion) {
                        $dvl = new DetalleVentaLote;
                        $dvl->setConnection($db->getName());
                        $dvl->id_detalle_venta = $lineas[$id]['detalle']->getKey();
                        $dvl->id_lote = $asignacion['id_lote'];
                        $dvl->cantidad = $this->conversiones->cantidadBase($asignacion['cantidad'], $lineas[$id]['unidad']->factor_conversion_base);
                        if (! $dvl->save()) {
                            throw ValidationException::withMessages(['lotes' => 'No se pudo registrar la asignación por lote.']);
                        }
                    }
                }
            }
            $this->movimientos->salidaVenta($venta, $productos, $actor);
            foreach ($pagos as $codigo => $pago) {
                $detalle = new DetallePago;
                $detalle->setConnection($db->getName());
                foreach (['id_venta' => $venta->getKey(), 'id_tipo_pago' => $catalogo[$codigo]->getKey(), 'monto' => $pago['monto'],
                    'referencia_pago' => $pago['referencia_pago'], 'fecha_pago' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')] as $campo => $valor) {
                    $detalle->{$campo} = $valor;
                }
                if (! $detalle->save()) {
                    throw ValidationException::withMessages(['pagos' => 'No se pudo registrar el pago.']);
                }
            }
            $this->cuadrar($venta);
            $venta->estado = 'CONFIRMADA';
            if (! $venta->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo confirmar la venta.']);
            }

            return $venta;
        });
    }

    protected function bloquearCatalogo(): array
    {
        return $this->pagos->catalogo(true);
    }

    public function normalizarDetalles(array $detalles): array
    {
        $resultado = [];
        foreach ($detalles as $detalle) {
            $id = $this->conversiones->entero($detalle['id_unidad_comercial'] ?? null, 'id_unidad_comercial');
            if (isset($resultado[$id])) {
                throw ValidationException::withMessages(['detalles' => 'Agrupa la cantidad de cada presentación en una sola línea.']);
            }
            $precio = $this->importes->importe($detalle['precio_esperado'] ?? null, 'precio_unitario');
            if ($precio === '0.0000') {
                throw ValidationException::withMessages(['precio_unitario' => 'El precio mostrado debe ser positivo.']);
            }
            $resultado[$id] = ['id_unidad_comercial' => $id, 'cantidad' => $this->conversiones->cantidadMovimiento($detalle['cantidad'] ?? null), 'precio_esperado' => $precio];
        }
        if ($resultado === []) {
            throw ValidationException::withMessages(['detalles' => 'Agrega al menos una presentación.']);
        }
        uksort($resultado, static fn (int|string $a, int|string $b): int => BigInteger::of($a)->compareTo($b));

        return $resultado;
    }

    private function ordenarPresentaciones(array $lineas, Producto $producto): array
    {
        $profundidad = static function (UnidadComercial $u) use ($producto): int {
            $nivel = 0;
            $visitados = [];
            while ($u->id_unidad_fraccionamiento !== null) {
                if (isset($visitados[(string) $u->getKey()])) {
                    throw ValidationException::withMessages(['conversion' => 'Cadena circular.']);
                }
                $visitados[(string) $u->getKey()] = true;
                $nivel++;
                $u = $producto->unidadesComerciales->firstWhere('id_unidad_comercial', $u->id_unidad_fraccionamiento);
            }

            return $nivel;
        };
        usort($lineas, static fn (array $a, array $b): int => BigInteger::of($b['unidad']->factor_conversion_base)->compareTo($a['unidad']->factor_conversion_base)
            ?: ($profundidad($b['unidad']) <=> $profundidad($a['unidad'])) ?: BigInteger::of($a['unidad']->getKey())->compareTo($b['unidad']->getKey()));

        return $lineas;
    }

    private function coincide(Venta $venta, string $numero, array $carrito, array $pagos, ?string $cliente, User $actor): bool
    {
        if ($venta->estado !== 'CONFIRMADA' || $venta->nro_comprobante !== $numero || (string) $venta->id_usuario !== (string) $actor->getKey()
            || ($cliente === null ? ! $this->clientes->esNoRegistrado($venta->cliente) : (string) $venta->id_cliente !== $cliente)) {
            return false;
        }
        $lineas = [];
        foreach ($venta->detalles()->orderBy('id_unidad_comercial')->get() as $d) {
            $lineas[] = ['id_unidad_comercial' => (string) $d->id_unidad_comercial, 'cantidad' => (string) $d->cantidad, 'precio_esperado' => $d->precio_unitario];
        }
        $existentes = $venta->pagos()->with('tipoPago')->get()->map(static fn (DetallePago $p): array => ['medio' => Str::upper(trim($p->tipoPago->nombre)),
            'monto' => $p->monto, 'referencia_pago' => $p->referencia_pago])->all();

        return $this->normalizarDetalles($lineas) === $carrito && $this->pagos->normalizar($existentes) === $pagos;
    }

    public function cuadrar(Venta $venta): void
    {
        $detalles = $venta->detalles()->with(['unidadComercial', 'asignacionesLote'])->get();
        $pagos = $venta->pagos()->get();
        $subtotales = [];
        foreach ($detalles as $d) {
            if ($this->importes->subtotal($d->cantidad, $d->precio_unitario) !== $d->subtotal) {
                throw ValidationException::withMessages(['total' => 'Subtotal de venta incompatible.']);
            }
            $base = '0';
            foreach ($d->asignacionesLote as $lote) {
                $base = $this->conversiones->sumar($base, $lote->cantidad);
            }
            if ($base !== $this->conversiones->cantidadBase($d->cantidad, $d->unidadComercial->factor_conversion_base)) {
                throw ValidationException::withMessages(['lotes' => 'La asignación por lote está incompleta.']);
            }
            $subtotales[] = $d->subtotal;
        }
        if ($detalles->isEmpty() || $pagos->isEmpty() || $this->importes->total($subtotales) !== $venta->monto_total
            || $this->importes->total($pagos->pluck('monto')->all()) !== $venta->monto_total) {
            throw ValidationException::withMessages(['total' => 'El total debe coincidir con detalles y pagos completos.']);
        }
        $db = $venta->getConnection();
        $principal = $db->table('movimiento_presentacion')->where('id_venta', $venta->getKey())->where('tipo', 'VENTA')->get();
        if ($principal->count() !== 1) {
            throw ValidationException::withMessages(['inventario' => 'Debe existir una única salida principal por venta.']);
        }
        $lineas = $db->table('detalle_movimiento_presentacion as m')->join('detalle_venta_lote as l', 'l.id_detalle_venta_lote', '=', 'm.id_detalle_venta_lote')
            ->join('detalle_venta as d', 'd.id_detalle_venta', '=', 'l.id_detalle_venta')->join('existencia_presentacion as e', 'e.id_existencia_presentacion', '=', 'm.id_existencia_presentacion')
            ->where('m.id_movimiento_presentacion', $principal->first()->id_movimiento_presentacion)->get(['m.cantidad', 'l.cantidad as cantidad_base', 'l.id_lote', 'e.id_lote as lote_fisico',
                'e.id_unidad_comercial', 'd.id_unidad_comercial as unidad_vendida', 'd.id_venta']);
        if ($lineas->count() !== $detalles->sum(static fn (DetalleVenta $d): int => $d->asignacionesLote->count())) {
            throw ValidationException::withMessages(['inventario' => 'La salida física no corresponde a todas las asignaciones.']);
        }
        foreach ($lineas as $l) {
            $d = $detalles->firstWhere('id_unidad_comercial', $l->unidad_vendida);
            if (! str_starts_with($l->cantidad, '-') || (string) $l->id_venta !== (string) $venta->getKey()
                || (string) $l->id_lote !== (string) $l->lote_fisico || (string) $l->id_unidad_comercial !== (string) $l->unidad_vendida
                || $this->conversiones->cantidadBase(substr($l->cantidad, 1), $d->unidadComercial->factor_conversion_base) !== (string) $l->cantidad_base) {
                throw ValidationException::withMessages(['inventario' => 'Producto, lote, presentación, signo o cantidad física incompatibles.']);
            }
        }
    }
}
