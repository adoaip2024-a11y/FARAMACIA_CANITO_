<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Producto;
use App\Models\User;
use Brick\Math\BigInteger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class CompraRecepcionService
{
    public function __construct(
        private readonly ConversionPresentacionService $conversiones,
        private readonly ImporteCompraService $importes,
        private readonly CompraConsultaService $consulta,
        private readonly LoteRegistroService $lotes,
        private readonly InventarioMatrizService $matriz,
        private readonly InventarioMovimientoService $movimientos,
    ) {}

    /** @param array{detalles:list<array{id_detalle_compra:int|string,lotes:list<array<string,mixed>>}>} $datos */
    public function recibir(int|string $idCompra, array $datos, User $actor): object
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        $esperados = $this->normalizar($datos['detalles'] ?? []);
        $db = (new Compra)->getConnection();

        return $db->transaction(function () use ($idCompra, $esperados, $actor, $db): object {
            $compra = $this->bloquearCompra($idCompra);
            $detalles = $compra->detalles()->with('unidadComercial')->orderBy('id_detalle_compra')->lockForUpdate()->get();
            $this->cuadrar($compra, $detalles);
            $existente = $db->table('movimiento_presentacion')->where('id_compra', $compra->getKey())->first();
            if ($compra->estado === 'CONFIRMADA') {
                if ($existente === null || ! $this->coincideRecepcion($compra, $esperados, $existente)) {
                    throw ValidationException::withMessages(['recepcion' => 'La compra ya está confirmada y esta solicitud no coincide con su recepción original.']);
                }

                return $existente;
            }
            if ($compra->estado !== 'BORRADOR' || $existente !== null) {
                throw ValidationException::withMessages(['recepcion' => 'La compra no admite una nueva recepción. Revisa su estado e historial.']);
            }
            $ids = $detalles->map(static fn (DetalleCompra $d): string => (string) $d->getKey())->all();
            $solicitados = array_keys($esperados);
            sort($ids, SORT_STRING);
            sort($solicitados, SORT_STRING);
            if ($ids !== array_map('strval', $solicitados)) {
                throw ValidationException::withMessages(['detalles' => 'Debes recibir exactamente todos los detalles de esta compra, sin detalles ajenos.']);
            }
            if ($db->table('lote')->whereIn('id_detalle_compra', $ids)->exists()) {
                throw ValidationException::withMessages(['recepcion' => 'Ya existen lotes asociados a esta compra pendiente. No se duplican ni se reparan automáticamente.']);
            }
            $productos = Producto::query()->whereIn('id_producto', $detalles->map(static fn (DetalleCompra $d): string => (string) $d->unidadComercial->id_producto)->unique()->all())
                ->orderBy('id_producto')->lockForUpdate()->get()->keyBy('id_producto');
            foreach ($productos as $producto) {
                $producto->setRelation('unidadesComerciales', $producto->unidadesComerciales()->orderBy('id_unidad_comercial')->lockForUpdate()->get());
                $this->conversiones->validarCadena($producto, $producto->unidadesComerciales);
                $this->matriz->asegurar($producto);
            }
            $grupos = [];
            foreach ($detalles as $detalle) {
                $producto = $productos->get($detalle->unidadComercial->id_producto);
                $unidad = $producto->unidadesComerciales->firstWhere('id_unidad_comercial', $detalle->id_unidad_comercial);
                $this->consulta->validarPresentacion($producto, $unidad);
                $filas = $esperados[(string) $detalle->getKey()];
                $total = '0';
                foreach ($filas as $fila) {
                    $total = $this->conversiones->sumar($total, $fila['cantidad']);
                }
                if ($total !== (string) $detalle->cantidad) {
                    throw ValidationException::withMessages(['cantidad' => 'La suma de las cantidades comerciales de los lotes debe coincidir con toda la cantidad comprada. No se admiten recepciones parciales.']);
                }
                $clave = (string) $producto->getKey();
                $grupos[$clave] ??= ['producto' => $producto, 'filas' => []];
                foreach ($filas as $fila) {
                    $base = $this->conversiones->cantidadBase($fila['cantidad'], $unidad->factor_conversion_base);
                    $lote = $this->lotes->crearPendiente($producto, $fila, $base, $detalle->getKey(), true);
                    $grupos[$clave]['filas'][] = ['id_lote' => (string) $lote->getKey(), 'id_unidad_comercial' => (string) $unidad->getKey(), 'cantidad' => $fila['cantidad']];
                }
            }
            $movimiento = $this->movimientos->entradaCompra($compra, array_values($grupos), $actor);
            $compra->estado = 'CONFIRMADA';
            if (! $compra->save()) {
                throw ValidationException::withMessages(['recepcion' => 'No se pudo confirmar la compra.']);
            }
            if (! $this->coincideRecepcion($compra, $esperados, $movimiento)) {
                throw ValidationException::withMessages(['recepcion' => 'La recepción no conserva la correspondencia exacta entre detalles, lotes y movimiento.']);
            }

            return $movimiento;
        });
    }

    protected function bloquearCompra(int|string $id): Compra
    {
        return Compra::query()->lockForUpdate()->findOrFail($id);
    }

    /** @param iterable<DetalleCompra> $detalles */
    public function cuadrar(Compra $compra, iterable $detalles): void
    {
        $subtotales = [];
        foreach ($detalles as $detalle) {
            $subtotal = $this->importes->subtotal($detalle->cantidad, $detalle->costo_unitario);
            if ($subtotal !== (string) $detalle->subtotal) {
                throw ValidationException::withMessages(['monto_total' => 'El subtotal de un detalle no coincide con su cantidad y costo.']);
            }
            $subtotales[] = $subtotal;
        }
        if ($subtotales === [] || $this->importes->total($subtotales) !== (string) $compra->monto_total) {
            throw ValidationException::withMessages(['monto_total' => 'El total de compra debe coincidir con la suma de todos sus detalles.']);
        }
    }

    /** @return array<string,list<array{codigo_lote:string,fecha_fabricacion:?string,fecha_vencimiento:?string,id_posicion:string,cantidad:string}>> */
    public function normalizar(array $detalles): array
    {
        $resultado = [];
        foreach ($detalles as $detalle) {
            $id = $this->conversiones->entero($detalle['id_detalle_compra'] ?? null, 'id_detalle_compra');
            if (isset($resultado[$id]) || ($detalle['lotes'] ?? []) === []) {
                throw ValidationException::withMessages(['detalles' => 'Cada detalle debe aparecer una sola vez y tener al menos un lote.']);
            }
            $filas = [];
            $identidades = [];
            foreach ($detalle['lotes'] as $fila) {
                [$codigo, $fabricacion, $vencimiento, $posicion] = $this->lotes->identificacion($fila);
                $identidad = json_encode([$codigo, $fabricacion, $vencimiento, $posicion], JSON_THROW_ON_ERROR);
                if (isset($identidades[$identidad])) {
                    throw ValidationException::withMessages(['lotes' => 'Agrupa la cantidad del mismo lote y ubicación en una sola línea del detalle.']);
                }
                $identidades[$identidad] = true;
                $filas[] = ['codigo_lote' => $codigo, 'fecha_fabricacion' => $fabricacion, 'fecha_vencimiento' => $vencimiento,
                    'id_posicion' => $posicion, 'cantidad' => $this->conversiones->cantidadMovimiento($fila['cantidad'] ?? null)];
            }
            usort($filas, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $resultado[$id] = $filas;
        }
        if ($resultado === []) {
            throw ValidationException::withMessages(['detalles' => 'Debes registrar los lotes de todos los detalles.']);
        }
        uksort($resultado, static fn (int|string $a, int|string $b): int => BigInteger::of($a)->compareTo($b));

        return $resultado;
    }

    private function coincideRecepcion(Compra $compra, array $esperados, object $movimiento): bool
    {
        if ($movimiento->tipo !== 'COMPRA' || $movimiento->clave_operacion !== 'COMPRA:'.$compra->getKey().':RECEPCION'
            || (string) $movimiento->id_compra !== (string) $compra->getKey() || $movimiento->id_ingreso !== null || $movimiento->id_egreso !== null || $movimiento->id_venta !== null) {
            return false;
        }
        $actuales = [];
        $esperadasFisicas = [];
        foreach ($compra->detalles()->with(['lotes', 'unidadComercial'])->orderBy('id_detalle_compra')->get() as $detalle) {
            $filas = [];
            $total = '0';
            foreach ($detalle->lotes as $lote) {
                if ((string) $lote->id_producto !== (string) $detalle->unidadComercial->id_producto) {
                    return false;
                }
                $cantidad = $this->conversiones->unidadesDestino($lote->cantidad_inicial, $detalle->unidadComercial->factor_conversion_base);
                $total = $this->conversiones->sumar($total, $cantidad);
                $filas[] = ['codigo_lote' => $lote->codigo_lote, 'fecha_fabricacion' => $lote->fecha_fabricacion?->toDateString(),
                    'fecha_vencimiento' => $lote->fecha_vencimiento?->toDateString(), 'id_posicion' => (string) $lote->id_posicion, 'cantidad' => $cantidad];
                $esperadasFisicas[(string) $lote->getKey()] = [(string) $detalle->unidadComercial->id_producto, (string) $detalle->id_unidad_comercial, $cantidad];
            }
            if ($total !== (string) $detalle->cantidad || $filas === []) {
                return false;
            }
            usort($filas, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            $actuales[(string) $detalle->getKey()] = $filas;
        }
        if ($actuales !== $esperados) {
            return false;
        }
        $lineas = $this->movimientos->filas($movimiento);
        if (count($lineas) !== count($esperadasFisicas)) {
            return false;
        }
        foreach ($lineas as $linea) {
            $id = (string) $linea->id_lote;
            if (($esperadasFisicas[$id] ?? null) !== [(string) $linea->id_producto, (string) $linea->id_unidad_comercial, $linea->cantidad]) {
                return false;
            }
            unset($esperadasFisicas[$id]);
        }

        return $esperadasFisicas === [];
    }
}
