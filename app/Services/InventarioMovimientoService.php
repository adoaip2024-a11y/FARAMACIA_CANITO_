<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use LogicException;

class InventarioMovimientoService
{
    public function __construct(
        private readonly ConversionPresentacionService $conversiones,
        private readonly InventarioMatrizService $matriz,
        private readonly InventarioFifoService $fifo,
        private readonly PoliticaPresentacionService $politica,
    ) {}

    public function ejecutar(int|string $producto, string $clave, User $usuario, Closure $coincide, Closure $crear): object
    {
        if (! $usuario->isActive() || ! $usuario->isAdministrator()) {
            throw new AuthorizationException;
        }

        return $this->registrarMovimiento($producto, $clave, $usuario, $coincide, $crear);
    }

    private function registrarMovimiento(int|string $producto, string $clave, User $usuario, Closure $coincide, Closure $crear): object
    {
        if (preg_match('/\A[A-Za-z0-9:_-]{1,150}\z/', $clave) !== 1) {
            throw ValidationException::withMessages(['clave_operacion' => 'La clave de operación es inválida.']);
        }
        $connection = (new Producto)->getConnection();
        $resolver = function (bool $soloExistente = false) use ($connection, $producto, $clave, $usuario, $coincide, $crear): object {
            $p = $this->bloquearProducto($connection->getName(), $producto);
            $previo = $connection->table('movimiento_presentacion')->where('clave_operacion', $clave)->first();
            if ($previo !== null) {
                if ((string) $previo->id_usuario !== (string) $usuario->getKey() || ! $coincide($previo, $p)) {
                    throw ValidationException::withMessages(['clave_operacion' => 'Esta clave ya documenta otra operación. No se vuelve a contabilizar.']);
                }

                return $previo;
            }
            if ($soloExistente) {
                throw ValidationException::withMessages(['clave_operacion' => 'El documento existente necesita revisión antes de reintentar.']);
            }
            $this->matriz->asegurar($p);

            return $crear($p);
        };
        try {
            return $connection->transaction(fn (): object => $resolver());
        } catch (UniqueConstraintViolationException $error) {
            if (! in_array($error->index, ['uq_mp_operacion', 'uq_ni_documento', 'uq_ne_documento'], true)) {
                throw $error;
            }

            return $connection->transaction(fn (): object => $resolver(true));
        }
    }

    protected function bloquearProducto(string $conexion, int|string $producto): Producto
    {
        return Producto::on($conexion)->lockForUpdate()->findOrFail($producto);
    }

    /** @param list<array{id_lote:int|string,id_unidad_comercial:int|string,cantidad:mixed}> $filas
     * @return list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}>
     */
    public function normalizar(array $filas): array
    {
        if ($filas === []) {
            throw ValidationException::withMessages(['cantidad' => 'El movimiento debe tener detalles.']);
        }
        $resultado = [];
        foreach ($filas as $fila) {
            $lote = $this->conversiones->entero($fila['id_lote'] ?? null, 'id_lote');
            $unidad = $this->conversiones->entero($fila['id_unidad_comercial'] ?? null, 'id_unidad_comercial');
            $clave = $lote.':'.$unidad;
            if (isset($resultado[$clave])) {
                throw ValidationException::withMessages(['cantidad' => 'No se permite repetir la pareja lote y presentación en un documento.']);
            }
            $resultado[$clave] = ['id_lote' => $lote, 'id_unidad_comercial' => $unidad,
                'cantidad' => $this->conversiones->cantidadMovimiento($fila['cantidad'] ?? null)];
        }
        ksort($resultado, SORT_STRING);

        return array_values($resultado);
    }

    public function ajuste(int|string $producto, array $datos, User $usuario): object
    {
        $tipo = match ($datos['operacion'] ?? null) {
            'ENTRADA' => 'INGRESO', 'SALIDA' => 'EGRESO',
            default => throw ValidationException::withMessages(['operacion' => 'Selecciona entrada o salida de ajuste.']),
        };
        $filas = $this->normalizar([['id_lote' => $datos['id_lote'], 'id_unidad_comercial' => $datos['id_unidad_comercial'], 'cantidad' => $datos['cantidad']]]);
        $motivo = ($tipo === 'INGRESO' ? 'AJUSTE_ENTRADA: ' : 'AJUSTE_SALIDA: ').trim($datos['motivo']);
        $observacion = $this->observacion($datos);
        $clave = $datos['clave_operacion'];

        return $this->ejecutar($producto, $clave, $usuario,
            fn (object $m, Producto $p): bool => $this->coincideCabecera($m, $tipo, $motivo, $observacion)
                && $this->coincideFilas($m, $p, $filas, $tipo === 'EGRESO'),
            fn (Producto $p): object => $this->documentar($p, $tipo, $clave, $usuario, $filas, $motivo, $observacion),
        );
    }

    public function salidaFifo(int|string $producto, array $datos, User $usuario): object
    {
        $cantidad = $this->conversiones->cantidadMovimiento($datos['cantidad']);
        $unidad = $this->conversiones->entero($datos['id_unidad_comercial'], 'id_unidad_comercial');
        $motivo = 'SALIDA_FIFO: '.trim($datos['motivo']);
        $observacion = $this->observacion($datos);
        $clave = $datos['clave_operacion'];

        return $this->ejecutar($producto, $clave, $usuario,
            function (object $m, Producto $p) use ($motivo, $observacion, $unidad, $cantidad): bool {
                if (! $this->coincideCabecera($m, 'EGRESO', $motivo, $observacion)) {
                    return false;
                }
                $total = '0';
                foreach ($this->filas($m) as $fila) {
                    if ((string) $fila->id_producto !== (string) $p->getKey() || (string) $fila->id_unidad_comercial !== $unidad || ! str_starts_with($fila->cantidad, '-')) {
                        return false;
                    }
                    $total = $this->conversiones->sumar($total, substr($fila->cantidad, 1));
                }

                return $total === $cantidad;
            },
            function (Producto $p) use ($unidad, $cantidad, $clave, $usuario, $motivo, $observacion): object {
                if ($p->estado !== Producto::ACTIVE_STATUS) {
                    throw ValidationException::withMessages(['inventario' => 'La salida FIFO requiere un producto activo.']);
                }
                $u = $p->unidadesComerciales()->findOrFail($unidad);
                $plan = $this->fifo->seleccionar($p, $u, $cantidad);

                return $this->documentar($p, 'EGRESO', $clave, $usuario, $plan, $motivo, $observacion);
            },
        );
    }

    public function apertura(int|string $producto, array $datos, User $usuario, ?Venta $venta = null): object
    {
        if ($venta === null ? (! $usuario->isActive() || ! $usuario->isAdministrator()) : ! $usuario->puedeOperarVentas()) {
            throw new AuthorizationException;
        }
        if ($venta !== null && ($venta->getConnection()->transactionLevel() === 0 || $venta->estado !== 'BORRADOR'
            || (string) $venta->id_usuario !== (string) $usuario->getKey())) {
            throw new LogicException('La apertura de venta debe pertenecer a su transacción y usuario creador.');
        }
        $cantidad = $this->conversiones->cantidadMovimiento($datos['cantidad']);
        $clave = $datos['clave_operacion'];
        $observacion = 'APERTURA: '.trim($datos['motivo']).(($this->observacion($datos) === null) ? '' : ' | '.$this->observacion($datos));
        $loteId = $this->conversiones->entero($datos['id_lote'], 'id_lote');
        $unidadId = $this->conversiones->entero($datos['id_unidad_comercial'], 'id_unidad_comercial');

        return $this->registrarMovimiento($producto, $clave, $usuario,
            function (object $m, Producto $p) use ($observacion, $cantidad, $loteId, $unidadId, $venta): bool {
                $filas = $this->filas($m);
                $origen = array_values(array_filter($filas, static fn (object $f): bool => str_starts_with($f->cantidad, '-')));
                $unidad = $p->unidadesComerciales()->find($unidadId);
                $destino = $unidad?->id_unidad_fraccionamiento === null ? null : $p->unidadesComerciales()->find($unidad->id_unidad_fraccionamiento);
                if ($unidad === null || $destino === null) {
                    return false;
                }
                $entradas = array_values(array_filter($filas, static fn (object $f): bool => ! str_starts_with($f->cantidad, '-')));
                $obtenidas = $this->conversiones->cantidadBase($cantidad, $this->conversiones->unidadesDestino($unidad->factor_conversion_base, $destino->factor_conversion_base));

                return $m->tipo === 'APERTURA' && (string) ($m->id_venta ?? '') === (string) ($venta?->getKey() ?? '')
                    && $m->observacion === $observacion && count($filas) === 2 && count($origen) === 1 && count($entradas) === 1
                    && (string) $origen[0]->id_producto === (string) $p->getKey() && (string) $origen[0]->id_lote === $loteId
                    && (string) $origen[0]->id_unidad_comercial === $unidadId && $origen[0]->cantidad === '-'.$cantidad
                    && (string) $entradas[0]->id_producto === (string) $p->getKey() && (string) $entradas[0]->id_lote === $loteId
                    && (string) $entradas[0]->id_unidad_comercial === (string) $destino->getKey() && $entradas[0]->cantidad === $obtenidas;
            },
            function (Producto $p) use ($cantidad, $clave, $usuario, $observacion, $loteId, $unidadId, $venta): object {
                $unidades = $p->unidadesComerciales()->get();
                $origen = $unidades->firstWhere('id_unidad_comercial', $unidadId);
                $base = $unidades->firstWhere('es_unidad_base', true);
                $regla = $origen === null ? null : $this->politica->clasificacion($p, $origen, $base);
                if ($regla === null || ! $regla['permite_fraccionamiento'] || $origen->id_unidad_fraccionamiento === null) {
                    throw ValidationException::withMessages(['politica' => 'La apertura requiere una política de envase revisada y aprobada para esta presentación.']);
                }
                $destino = $unidades->firstWhere('id_unidad_comercial', $origen->id_unidad_fraccionamiento);
                $ratio = $this->conversiones->unidadesDestino($origen->factor_conversion_base, $destino->factor_conversion_base);
                $obtenidas = $this->conversiones->cantidadMovimiento($this->conversiones->cantidadBase($cantidad, $ratio));
                $lote = $this->lote($p, $loteId);
                $this->validarVigencia($p, $lote);
                $this->validarOrigen($p, $lote);
                $filas = [['id_lote' => $loteId, 'id_unidad_comercial' => (string) $origen->getKey(), 'cantidad' => '-'.$cantidad],
                    ['id_lote' => $loteId, 'id_unidad_comercial' => (string) $destino->getKey(), 'cantidad' => $obtenidas]];
                if ($this->conversiones->cantidadBase($cantidad, $origen->factor_conversion_base) !== $this->conversiones->cantidadBase($obtenidas, $destino->factor_conversion_base)) {
                    throw ValidationException::withMessages(['cantidad' => 'La apertura debe conservar exactamente las unidades base.']);
                }

                $cabecera = $venta === null ? null : $this->nuevaCabecera($p, 'APERTURA', $clave, $usuario, null, $observacion, venta: $venta->getKey());

                return $this->aplicar($p, 'APERTURA', $clave, $usuario, $filas, null, $observacion, cabecera: $cabecera);
            },
        );
    }

    /** @param list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}> $filas */
    public function documentar(Producto $producto, string $tipo, string $clave, User $usuario, array $filas, string $motivo, ?string $observacion, bool $inicial = false): object
    {
        $db = $producto->getConnection();
        if ($db->transactionLevel() === 0 || ! in_array($tipo, ['INGRESO', 'EGRESO'], true)) {
            throw new LogicException('El documento de inventario requiere una transacción y tipo válido.');
        }
        $this->matriz->asegurar($producto);
        $filas = $this->normalizar($filas);
        $entrada = $tipo === 'INGRESO';
        $tabla = $entrada ? 'nota_ingreso' : 'nota_egreso';
        $detalle = $entrada ? 'detalle_ingreso' : 'detalle_egreso';
        $fk = $entrada ? 'id_ingreso' : 'id_egreso';
        $fecha = CarbonImmutable::now('UTC');
        $documento = $db->table($tabla)->insertGetId(['fecha' => $fecha->toDateString(), 'hora' => $fecha->format('H:i:s'),
            'estado' => 'BORRADOR', 'motivo' => $motivo, 'nro_doc' => 'INV:'.$clave, 'observacion' => $observacion,
            'id_usuario' => $usuario->getKey()], $fk);
        $firmadas = [];
        foreach ($filas as $fila) {
            $unidad = $producto->unidadesComerciales()->find($fila['id_unidad_comercial']);
            if ($unidad === null) {
                throw ValidationException::withMessages(['id_unidad_comercial' => 'La presentación no pertenece al producto.']);
            }
            $lote = $this->lote($producto, $fila['id_lote']);
            $db->table($detalle)->insert([$fk => $documento, 'id_lote' => $lote->getKey(), 'id_unidad_comercial' => $unidad->getKey(),
                'cantidad' => $this->conversiones->cantidadBase($fila['cantidad'], $unidad->factor_conversion_base)]);
            $firmadas[] = array_replace($fila, ['cantidad' => ($entrada ? '' : '-').$fila['cantidad']]);
        }
        $movimiento = $this->aplicar($producto, $tipo, $clave, $usuario, $firmadas, $documento, $observacion, $inicial);
        $this->comprobarDocumento($producto, $movimiento, $documento);
        $db->table($tabla)->where($fk, $documento)->update(['estado' => 'CONFIRMADA']);

        return $movimiento;
    }

    private function comprobarDocumento(Producto $producto, object $movimiento, int $documento): void
    {
        $entrada = $movimiento->tipo === 'INGRESO';
        $fk = $entrada ? 'id_ingreso' : 'id_egreso';
        $detalles = $producto->getConnection()->table($entrada ? 'detalle_ingreso' : 'detalle_egreso')->where($fk, $documento)->get();
        $fisicas = $this->filas($movimiento);
        if ($detalles->count() !== count($fisicas) || $fisicas === []) {
            throw ValidationException::withMessages(['inventario' => 'El documento y el movimiento no contienen los mismos detalles.']);
        }
        foreach ($fisicas as $fila) {
            $salida = str_starts_with($fila->cantidad, '-');
            $unidad = $producto->unidadesComerciales()->find($fila->id_unidad_comercial);
            $detalle = $detalles->first(static fn (object $d): bool => (string) $d->id_lote === (string) $fila->id_lote && (string) $d->id_unidad_comercial === (string) $fila->id_unidad_comercial);
            if ($unidad === null || $detalle === null || $entrada === $salida || (string) $fila->id_producto !== (string) $producto->getKey()
                || (string) $detalle->cantidad !== $this->conversiones->cantidadBase(ltrim($fila->cantidad, '-'), $unidad->factor_conversion_base)) {
                throw ValidationException::withMessages(['inventario' => 'No coinciden producto, lote, presentación, cantidad o signo del documento y el movimiento.']);
            }
        }
    }

    /** @param list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}> $filas */
    private function aplicar(Producto $producto, string $tipo, string $clave, User $usuario, array $filas, ?int $documento, ?string $observacion, bool $inicial = false, ?object $cabecera = null): object
    {
        $db = $producto->getConnection();
        if ($db->transactionLevel() === 0) {
            throw new LogicException('No se puede modificar inventario fuera de una transacción.');
        }
        $cabecera ??= $this->nuevaCabecera($producto, $tipo, $clave, $usuario, $documento, $observacion);
        $movimiento = $cabecera->id_movimiento_presentacion;
        $lotes = [];
        foreach ($filas as $fila) {
            $lote = $this->lote($producto, $fila['id_lote']);
            if (! in_array($lote->estado, $inicial ? ['PENDIENTE'] : ['ACTIVO', 'BLOQUEADO'], true)) {
                throw ValidationException::withMessages(['id_lote' => 'El estado del lote no permite este movimiento.']);
            }
            $this->validarOrigen($producto, $lote, $inicial ? $documento : null, $tipo === 'COMPRA' ? $cabecera->id_compra : null);
            $existencia = $producto->existenciasPresentacion()->where('id_lote', $lote->getKey())
                ->where('id_unidad_comercial', $fila['id_unidad_comercial'])->lockForUpdate()->first();
            if ($existencia === null) {
                throw ValidationException::withMessages(['inventario' => 'La matriz de existencias está incompleta.']);
            }
            $salida = str_starts_with($fila['cantidad'], '-');
            $cantidad = $this->conversiones->cantidadMovimiento($salida ? substr($fila['cantidad'], 1) : $fila['cantidad']);
            $saldo = $salida ? $this->conversiones->restar($existencia->cantidad, $cantidad) : $this->conversiones->sumar($existencia->cantidad, $cantidad);
            $db->table('existencia_presentacion')->where('id_existencia_presentacion', $existencia->getKey())->update(['cantidad' => $saldo]);
            $db->table('detalle_movimiento_presentacion')->insert(['id_movimiento_presentacion' => $movimiento,
                'id_existencia_presentacion' => $existencia->getKey(), 'id_detalle_venta_lote' => $tipo === 'VENTA' ? $fila['id_detalle_venta_lote'] : null, 'cantidad' => $fila['cantidad']]);
            $lotes[(string) $lote->getKey()] = $lote;
        }
        $unidades = $producto->unidadesComerciales()->get();
        foreach ($lotes as $lote) {
            $saldo = $this->matriz->saldoFisico($lote->existenciasPresentacion()->get(), $unidades);
            if ($tipo === 'APERTURA' && $saldo !== (string) $lote->cantidad_disponible) {
                throw ValidationException::withMessages(['inventario' => 'La apertura alteró las unidades base del lote.']);
            }
            $valores = ['cantidad_disponible' => $saldo];
            if ($inicial) {
                if ($saldo !== (string) $lote->cantidad_inicial) {
                    throw ValidationException::withMessages(['inventario' => 'El ingreso inicial debe coincidir con la suma de todas las presentaciones del lote.']);
                }
                $valores['estado'] = $lote->fecha_vencimiento !== null && $lote->fecha_vencimiento->toDateString() < CarbonImmutable::now('America/La_Paz')->toDateString() ? 'BLOQUEADO' : 'ACTIVO';
            }
            $db->table('lote')->where('id_lote', $lote->getKey())->update($valores);
        }

        return $db->table('movimiento_presentacion')->where('id_movimiento_presentacion', $movimiento)->first();
    }

    private function nuevaCabecera(Producto $producto, string $tipo, string $clave, User $usuario, ?int $documento, ?string $observacion, int|string|null $compra = null, int|string|null $venta = null): object
    {
        $db = $producto->getConnection();
        $id = $db->table('movimiento_presentacion')->insertGetId([
            'tipo' => $tipo, 'fecha' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'), 'clave_operacion' => $clave,
            'observacion' => $observacion, 'id_usuario' => $usuario->getKey(), 'id_compra' => $compra, 'id_venta' => $venta,
            'id_ingreso' => $tipo === 'INGRESO' ? $documento : null, 'id_egreso' => $tipo === 'EGRESO' ? $documento : null,
        ], 'id_movimiento_presentacion');

        return $db->table('movimiento_presentacion')->where('id_movimiento_presentacion', $id)->first();
    }

    /** @param list<array{producto:Producto,filas:list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}>}> $grupos */
    public function entradaCompra(Compra $compra, array $grupos, User $usuario): object
    {
        if (! $usuario->isActive() || ! $usuario->isAdministrator()) {
            throw new AuthorizationException;
        }
        $db = $compra->getConnection();
        if ($db->transactionLevel() === 0 || $compra->estado !== 'BORRADOR' || $grupos === []) {
            throw new LogicException('La entrada de compra requiere su transacción de recepción completa en BORRADOR.');
        }
        $detalles = $compra->detalles()->get()->keyBy('id_detalle_compra');
        $totales = [];
        $vistos = [];
        foreach ($grupos as $grupo) {
            $p = $grupo['producto'];
            if ($p->getConnection()->getName() !== $db->getName()) {
                throw new LogicException('La compra y sus productos deben compartir la misma conexión.');
            }
            foreach ($this->normalizar($grupo['filas']) as $fila) {
                if (isset($vistos[$fila['id_lote']])) {
                    throw ValidationException::withMessages(['lotes' => 'Un lote de recepción no puede contabilizarse dos veces.']);
                }
                $vistos[$fila['id_lote']] = true;
                $lote = $this->lote($p, $fila['id_lote']);
                $detalle = $detalles->get($lote->id_detalle_compra);
                $unidad = $p->unidadesComerciales()->find($fila['id_unidad_comercial']);
                if ($detalle === null || $unidad === null || (string) $detalle->id_unidad_comercial !== (string) $unidad->getKey()
                    || $lote->estado !== 'PENDIENTE' || (string) $lote->cantidad_disponible !== '0') {
                    throw ValidationException::withMessages(['lotes' => 'No coinciden compra, detalle, producto, lote o presentación de recepción.']);
                }
                $base = $this->conversiones->cantidadBase($fila['cantidad'], $unidad->factor_conversion_base);
                if ($base !== (string) $lote->cantidad_inicial) {
                    throw ValidationException::withMessages(['cantidad' => 'La entrada física debe coincidir con la cantidad inicial del lote.']);
                }
                $id = (string) $detalle->getKey();
                $totales[$id] = $this->conversiones->sumar($totales[$id] ?? '0', $base);
            }
        }
        if ($detalles->isEmpty() || count($totales) !== $detalles->count()) {
            throw ValidationException::withMessages(['lotes' => 'Todos los detalles deben recibirse completamente.']);
        }
        foreach ($detalles as $detalle) {
            $unidad = $detalle->unidadComercial;
            if (($totales[(string) $detalle->getKey()] ?? '0') !== $this->conversiones->cantidadBase($detalle->cantidad, $unidad->factor_conversion_base)) {
                throw ValidationException::withMessages(['cantidad' => 'La suma de lotes debe igualar toda la cantidad comprada en unidades base.']);
            }
        }
        $clave = 'COMPRA:'.$compra->getKey().':RECEPCION';
        $cabecera = $this->nuevaCabecera($grupos[0]['producto'], 'COMPRA', $clave, $usuario, null, null, $compra->getKey());
        foreach ($grupos as $grupo) {
            $this->matriz->asegurar($grupo['producto']);
            $this->aplicar($grupo['producto'], 'COMPRA', $clave, $usuario, $this->normalizar($grupo['filas']), null, null, true, $cabecera);
        }

        return $cabecera;
    }

    /** @param iterable<Producto> $productos */
    public function salidaVenta(Venta $venta, iterable $productos, User $usuario): object
    {
        if (! $usuario->puedeOperarVentas()) {
            throw new AuthorizationException;
        }
        $db = $venta->getConnection();
        if ($db->transactionLevel() === 0 || $venta->estado !== 'BORRADOR' || (string) $venta->id_usuario !== (string) $usuario->getKey()) {
            throw new LogicException('La salida requiere la transacción de la venta y su usuario creador.');
        }
        $porProducto = [];
        foreach ($productos as $p) {
            $porProducto[(string) $p->getKey()] = $p;
        }
        $grupos = [];
        $detalles = $venta->detalles()->with(['unidadComercial', 'asignacionesLote'])->get();
        if ($detalles->isEmpty()) {
            throw ValidationException::withMessages(['detalles' => 'La venta debe tener detalles y lotes.']);
        }
        foreach ($detalles as $detalle) {
            $unidad = $detalle->unidadComercial;
            $p = $porProducto[(string) $unidad->id_producto] ?? null;
            if ($p === null || $p->getConnection()->getName() !== $db->getName()) {
                throw new LogicException('Producto o conexión de venta incompatible.');
            }
            $totalBase = '0';
            foreach ($detalle->asignacionesLote as $asignacion) {
                $lote = $this->lote($p, $asignacion->id_lote);
                $this->validarVigencia($p, $lote);
                $cantidad = $this->conversiones->cantidadMovimiento($this->conversiones->unidadesDestino($asignacion->cantidad, $unidad->factor_conversion_base));
                $totalBase = $this->conversiones->sumar($totalBase, $asignacion->cantidad);
                $grupos[(string) $p->getKey()][] = ['id_lote' => (string) $lote->getKey(), 'id_unidad_comercial' => (string) $unidad->getKey(),
                    'cantidad' => '-'.$cantidad, 'id_detalle_venta_lote' => $asignacion->getKey()];
            }
            if ($totalBase !== $this->conversiones->cantidadBase($detalle->cantidad, $unidad->factor_conversion_base)) {
                throw ValidationException::withMessages(['lotes' => 'Las asignaciones por lote no coinciden con toda la cantidad vendida en unidades base.']);
            }
        }
        $clave = 'VENTA:'.$venta->getKey().':SALIDA';
        $primerProducto = $porProducto[array_key_first($grupos)];
        $cabecera = $this->nuevaCabecera($primerProducto, 'VENTA', $clave, $usuario, null, null, venta: $venta->getKey());
        foreach ($grupos as $id => $filas) {
            $this->matriz->verificarCompleta($porProducto[$id], true);
            $this->aplicar($porProducto[$id], 'VENTA', $clave, $usuario, $filas, null, null, cabecera: $cabecera);
        }

        return $cabecera;
    }

    private function lote(Producto $producto, int|string $id): Lote
    {
        $lote = $producto->lotes()->whereKey($id)->lockForUpdate()->first();
        if ($lote === null) {
            throw ValidationException::withMessages(['id_lote' => 'El lote no pertenece al producto.']);
        }

        return $lote;
    }

    private function validarVigencia(Producto $producto, Lote $lote): void
    {
        $hoy = CarbonImmutable::now('America/La_Paz')->toDateString();
        if ($producto->estado !== 'ACTIVO' || $lote->estado !== 'ACTIVO'
            || ($producto->requiere_vencimiento && $lote->fecha_vencimiento === null)
            || ($lote->fecha_vencimiento !== null && $lote->fecha_vencimiento->toDateString() < $hoy)) {
            throw ValidationException::withMessages(['id_lote' => 'El producto o lote está inactivo, bloqueado o vencido.']);
        }
    }

    private function validarOrigen(Producto $producto, Lote $lote, ?int $ingresoInicial = null, int|string|null $compraEnRecepcion = null): void
    {
        $db = $producto->getConnection();
        $notas = $db->table('detalle_ingreso as di')->join('nota_ingreso as n', 'n.id_ingreso', '=', 'di.id_ingreso')
            ->where('di.id_lote', $lote->getKey())->where('n.motivo', 'INVENTARIO_INICIAL')
            ->where('n.estado', '<>', 'CANCELADA')->select(['n.id_ingreso', 'n.estado'])->distinct()->get();
        if ($lote->id_detalle_compra !== null) {
            $compra = $db->table('detalle_compra as d')->join('unidad_comercial as u', 'u.id_unidad_comercial', '=', 'd.id_unidad_comercial')
                ->join('compra as c', 'c.id_compra', '=', 'd.id_compra')->where('d.id_detalle_compra', $lote->id_detalle_compra)
                ->where('u.id_producto', $producto->getKey())
                ->when($compraEnRecepcion !== null,
                    static fn (Builder $q): Builder => $q->where('c.id_compra', $compraEnRecepcion)->where('c.estado', 'BORRADOR'),
                    static fn (Builder $q): Builder => $q->where('c.estado', 'CONFIRMADA'))->exists();
            if (! $compra || $notas->isNotEmpty()) {
                throw ValidationException::withMessages(['inventario' => 'El origen de compra del lote es incompatible o está duplicado.']);
            }
        } elseif ($notas->count() !== 1
            || ($ingresoInicial === null ? $notas->first()->estado !== 'CONFIRMADA' : (string) $notas->first()->id_ingreso !== (string) $ingresoInicial)) {
            throw ValidationException::withMessages(['inventario' => 'El lote debe tener un único origen documentado de inventario inicial.']);
        }
    }

    public function coincideCabecera(object $movimiento, string $tipo, string $motivo, ?string $observacion): bool
    {
        if ($movimiento->tipo !== $tipo || $movimiento->observacion !== $observacion || $movimiento->id_compra !== null || $movimiento->id_venta !== null) {
            return false;
        }
        $entrada = $tipo === 'INGRESO';
        $fk = $entrada ? 'id_ingreso' : 'id_egreso';
        $nota = (new Producto)->getConnection()->table($entrada ? 'nota_ingreso' : 'nota_egreso')->where($fk, $movimiento->{$fk})->first();

        return $nota !== null && $nota->estado === 'CONFIRMADA' && $nota->motivo === $motivo
            && $nota->observacion === $observacion && (string) $nota->id_usuario === (string) $movimiento->id_usuario;
    }

    /**
     * Filas físicas del movimiento, siempre como texto: MariaDB entrega los BIGINT como enteros nativos
     * y todas las comparaciones del inventario son exactas sobre texto.
     *
     * @return list<object{id_producto: string, id_lote: string, id_unidad_comercial: string, cantidad: string}>
     */
    public function filas(object $movimiento): array
    {
        $filas = (new Producto)->getConnection()->table('detalle_movimiento_presentacion as d')->join('existencia_presentacion as e',
            'e.id_existencia_presentacion', '=', 'd.id_existencia_presentacion')->where('d.id_movimiento_presentacion', $movimiento->id_movimiento_presentacion)
            ->orderBy('e.id_lote')->orderBy('e.id_unidad_comercial')->get(['e.id_producto', 'e.id_lote', 'e.id_unidad_comercial', 'd.cantidad'])->all();

        return array_map(static fn (object $fila): object => (object) [
            'id_producto' => (string) $fila->id_producto, 'id_lote' => (string) $fila->id_lote,
            'id_unidad_comercial' => (string) $fila->id_unidad_comercial, 'cantidad' => (string) $fila->cantidad,
        ], $filas);
    }

    public function coincideFilas(object $movimiento, Producto $producto, array $esperadas, bool $salida): bool
    {
        $actuales = [];
        foreach ($this->filas($movimiento) as $fila) {
            if ((string) $fila->id_producto !== (string) $producto->getKey()) {
                return false;
            }
            $actuales[$fila->id_lote.':'.$fila->id_unidad_comercial] = ['id_lote' => (string) $fila->id_lote, 'id_unidad_comercial' => (string) $fila->id_unidad_comercial, 'cantidad' => $fila->cantidad];
        }
        $esperadas = array_map(static fn (array $f): array => array_replace($f, ['cantidad' => ($salida ? '-' : '').$f['cantidad']]), $this->normalizar($esperadas));
        ksort($actuales, SORT_STRING);

        return array_values($actuales) === $esperadas;
    }

    public function observacion(array $datos): ?string
    {
        $valor = trim($datos['observacion'] ?? '');

        return $valor === '' ? null : $valor;
    }
}
