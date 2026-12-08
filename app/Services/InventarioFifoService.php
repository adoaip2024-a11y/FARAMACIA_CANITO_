<?php

namespace App\Services;

use App\Models\ExistenciaPresentacion;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\UnidadComercial;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class InventarioFifoService
{
    public function __construct(private readonly ConversionPresentacionService $conversiones) {}

    /** @return Builder<Lote> */
    public function consultaLotes(int|string $producto): Builder
    {
        return Lote::query()->where('lote.id_producto', $producto)->select('lote.*')->selectRaw("COALESCE(
            (SELECT MIN(m.fecha) FROM detalle_movimiento_presentacion d
                JOIN existencia_presentacion e ON e.id_existencia_presentacion=d.id_existencia_presentacion
                JOIN movimiento_presentacion m ON m.id_movimiento_presentacion=d.id_movimiento_presentacion
                LEFT JOIN nota_ingreso n ON n.id_ingreso=m.id_ingreso
                WHERE e.id_lote=lote.id_lote AND d.cantidad>0
                AND (m.tipo='COMPRA' OR (m.tipo='INGRESO' AND n.motivo='INVENTARIO_INICIAL'))),
            (SELECT TIMESTAMP(c.fecha) FROM detalle_compra dc JOIN compra c ON c.id_compra=dc.id_compra
                WHERE dc.id_detalle_compra=lote.id_detalle_compra),
            (SELECT MIN(TIMESTAMP(n.fecha,n.hora)) FROM detalle_ingreso di JOIN nota_ingreso n ON n.id_ingreso=di.id_ingreso
                WHERE di.id_lote=lote.id_lote AND n.motivo='INVENTARIO_INICIAL' AND n.estado='CONFIRMADA')
        ) AS fecha_ingreso_fifo")
            ->orderByRaw('fecha_ingreso_fifo IS NOT NULL')->orderBy('fecha_ingreso_fifo')->orderBy('lote.id_lote');
    }

    /** @param list<array{id_lote:int|string,fecha_fifo:?string,cantidad:string,pendiente_apertura:bool}> $lotes
     * @return list<array{id_lote:string,cantidad:string}>
     */
    public function planificar(array $lotes, mixed $cantidad, string $criterio = 'FIFO'): array
    {
        $pendiente = $this->conversiones->cantidadMovimiento($cantidad);
        $lotes = $this->ordenar($lotes, $criterio);
        $plan = [];
        foreach ($lotes as $lote) {
            $disponible = $this->conversiones->entero($lote['cantidad'], 'cantidad', true);
            if ($disponible === '0' && ! $lote['pendiente_apertura']) {
                continue;
            }
            if ($lote['fecha_fifo'] === null) {
                throw ValidationException::withMessages(['inventario' => 'Hay existencias sin un ingreso documentado para ordenar FIFO.']);
            }
            $tomar = BigInteger::of($disponible)->isLessThan($pendiente) ? $disponible : $pendiente;
            if ($tomar !== '0') {
                $plan[] = ['id_lote' => (string) $lote['id_lote'], 'cantidad' => $tomar];
                $pendiente = $this->conversiones->restar($pendiente, $tomar);
            }
            if ($pendiente === '0') {
                return $plan;
            }
            if ($lote['pendiente_apertura']) {
                throw ValidationException::withMessages(['cantidad' => 'El lote FIFO más antiguo necesita una apertura documentada antes de usar un lote posterior.']);
            }
        }
        throw ValidationException::withMessages(['cantidad' => 'No hay suficientes presentaciones físicas disponibles en lotes vigentes.']);
    }

    /** @return list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}> */
    public function seleccionar(Producto $producto, UnidadComercial $unidad, mixed $cantidad, string $criterio = 'FIFO'): array
    {
        $unidades = $producto->unidadesComerciales()->get();
        $contenedoras = [(string) $unidad->getKey() => true];
        do {
            $antes = count($contenedoras);
            foreach ($unidades as $candidata) {
                if ($candidata->id_unidad_fraccionamiento !== null && isset($contenedoras[(string) $candidata->id_unidad_fraccionamiento])) {
                    $contenedoras[(string) $candidata->getKey()] = true;
                }
            }
        } while (count($contenedoras) !== $antes);
        unset($contenedoras[(string) $unidad->getKey()]);
        $lotes = $this->lotesVigentes($producto);
        $filas = [];
        foreach ($lotes as $lote) {
            $existencias = $lote->existenciasPresentacion;
            $filas[] = ['id_lote' => (string) $lote->getKey(), 'fecha_fifo' => $lote->fecha_ingreso_fifo, 'fecha_vencimiento' => $lote->fecha_vencimiento?->toDateString(),
                'cantidad' => (string) ($existencias->firstWhere('id_unidad_comercial', $unidad->getKey())?->cantidad ?? '0'),
                'pendiente_apertura' => $existencias->contains(static fn (ExistenciaPresentacion $e): bool => isset($contenedoras[(string) $e->id_unidad_comercial]) && BigInteger::of($e->cantidad)->isPositive())];
        }

        return array_map(static fn (array $fila): array => $fila + ['id_unidad_comercial' => (string) $unidad->getKey()], $this->planificar($filas, $cantidad, $criterio));
    }

    /** @param list<array<string,mixed>> $lotes
     * @return list<array<string,mixed>>
     */
    public function ordenar(array $lotes, string $criterio): array
    {
        if (! in_array($criterio, ['FIFO', 'FEFO'], true)) {
            throw ValidationException::withMessages(['criterio' => 'Criterio de salida no admitido.']);
        }
        usort($lotes, static function (array $a, array $b) use ($criterio): int {
            $vencimiento = $criterio === 'FEFO' ? (($a['fecha_vencimiento'] ?? '9999-12-31') <=> ($b['fecha_vencimiento'] ?? '9999-12-31')) : 0;

            return $vencimiento ?: (($a['fecha_fifo'] ?? '') <=> ($b['fecha_fifo'] ?? '')) ?: BigInteger::of($a['id_lote'])->compareTo($b['id_lote']);
        });

        return $lotes;
    }

    /** @return Collection<int,Lote> */
    public function lotesVigentes(Producto $producto): Collection
    {
        $hoy = CarbonImmutable::now('America/La_Paz')->toDateString();
        $query = $this->consultaLotes($producto->getKey())->where('lote.estado', 'ACTIVO')
            ->where('cantidad_disponible', '>', 0)->where(static fn (Builder $q): Builder => $q->whereNull('fecha_vencimiento')->orWhere('fecha_vencimiento', '>=', $hoy));
        if ($producto->requiere_vencimiento) {
            $query->whereNotNull('fecha_vencimiento');
        }
        if ($producto->getConnection()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->with('existenciasPresentacion')->get();
    }

    /** @param list<int|string> $permitidas */
    public function aperturasNecesarias(Producto $producto, UnidadComercial $destino, mixed $cantidad, array $permitidas): array
    {
        [$unidades, $lotes] = $this->escenarioVenta($producto);

        return $this->planificarAperturas($lotes, $unidades, (string) $destino->getKey(), $cantidad, $permitidas);
    }

    /** @param list<array{id_lote:string,fecha_fifo:?string,fecha_vencimiento:?string,cantidades:array<int|string,string>}> $lotes
     * @param  array<int|string,array{factor:string,destino:?string}>  $unidades
     * @param  list<int|string>  $permitidas
     * @return list<array{id_lote:string,id_unidad_comercial:string,cantidad:string}>
     */
    public function planificarAperturas(array $lotes, array $unidades, string $destino, mixed $cantidad, array $permitidas): array
    {
        return $this->simular($lotes, $unidades, $destino, $cantidad, $permitidas)['aperturas'];
    }

    /** @return array{stock_directo: string, stock_vendible: string, requiere_apertura: bool} */
    public function disponibilidadVenta(Producto $producto, UnidadComercial $unidad, array $permitidas): array
    {
        [$unidades, $lotes] = $this->escenarioVenta($producto);
        $destino = (string) $unidad->getKey();
        $caminos = $this->caminosDeApertura($unidades, $destino, $permitidas);
        $directo = BigInteger::zero();
        $total = BigInteger::zero();
        $requiereApertura = false;
        foreach ($this->ordenar($lotes, 'FEFO') as $lote) {
            $cantidad = $this->cantidadConvertible($lote['cantidades'], $caminos, $unidades, $destino);
            if ($cantidad === '0') {
                continue;
            }
            if ($lote['fecha_fifo'] === null) {
                break;
            }
            $listas = (string) ($lote['cantidades'][$destino] ?? '0');
            if ($total->isZero()) {
                $requiereApertura = $listas === '0';
            }
            $directo = $directo->plus($listas);
            $total = $total->plus($cantidad);
        }

        return ['stock_directo' => (string) $directo, 'stock_vendible' => (string) $total, 'requiere_apertura' => $requiereApertura];
    }

    private function escenarioVenta(Producto $producto): array
    {
        $unidades = [];
        foreach ($producto->unidadesComerciales as $u) {
            $unidades[(string) $u->getKey()] = ['factor' => (string) $u->factor_conversion_base, 'destino' => $u->id_unidad_fraccionamiento === null ? null : (string) $u->id_unidad_fraccionamiento];
        }
        $lotes = [];
        foreach ($this->lotesVigentes($producto) as $lote) {
            $lotes[] = ['id_lote' => (string) $lote->getKey(), 'fecha_fifo' => $lote->fecha_ingreso_fifo,
                'fecha_vencimiento' => $lote->fecha_vencimiento?->toDateString(), 'cantidades' => $lote->existenciasPresentacion->pluck('cantidad', 'id_unidad_comercial')->all()];
        }

        return [$unidades, $lotes];
    }

    private function caminosDeApertura(array $unidades, string $destino, array $permitidas): array
    {
        if (! isset($unidades[$destino])) {
            throw ValidationException::withMessages(['presentacion' => 'Presentación de destino inexistente.']);
        }
        $caminos = [$destino => []];
        $permitidas = array_map('strval', $permitidas);
        foreach ($unidades as $id => $unidad) {
            $camino = [];
            $cursor = (string) $id;
            $visitados = [];
            while ($cursor !== $destino) {
                if (isset($visitados[$cursor]) || ! isset($unidades[$cursor])) {
                    throw ValidationException::withMessages(['conversion' => 'Cadena de fraccionamiento inválida.']);
                }
                $visitados[$cursor] = true;
                if ($unidades[$cursor]['destino'] === null || ! in_array($cursor, $permitidas, true)) {
                    break;
                }
                $camino[] = $cursor;
                $cursor = $unidades[$cursor]['destino'];
            }
            if ($cursor === $destino) {
                $caminos[(string) $id] = $camino;
            }
        }
        uasort($caminos, static fn (array $a, array $b): int => count($a) <=> count($b) ?: strcmp(implode(':', $a), implode(':', $b)));

        return $caminos;
    }

    private function cantidadConvertible(array $saldos, array $caminos, array $unidades, string $destino): string
    {
        $convertibles = '0';
        foreach ($caminos as $id => $camino) {
            $ratio = $this->conversiones->unidadesDestino($unidades[$id]['factor'], $unidades[$destino]['factor']);
            $convertibles = $this->conversiones->sumar($convertibles, $this->conversiones->cantidadBase($saldos[$id] ?? '0', $ratio));
        }

        return $convertibles;
    }

    public function simular(array $lotes, array $unidades, string $destino, mixed $cantidad, array $permitidas): array
    {
        $pendiente = $this->conversiones->cantidadMovimiento($cantidad);
        $caminos = $this->caminosDeApertura($unidades, $destino, $permitidas);
        $acciones = [];
        $asignaciones = [];
        $lotes = $this->ordenar($lotes, 'FEFO');
        foreach ($lotes as &$lote) {
            $saldos = $lote['cantidades'];
            $convertibles = $this->cantidadConvertible($saldos, $caminos, $unidades, $destino);
            if ($convertibles === '0') {
                continue;
            }
            if ($lote['fecha_fifo'] === null) {
                throw ValidationException::withMessages(['inventario' => 'Hay stock sin origen documentado.']);
            }
            $necesarias = BigInteger::of($convertibles)->isLessThan($pendiente) ? $convertibles : $pendiente;
            while (BigInteger::of($saldos[$destino] ?? '0')->isLessThan($necesarias)) {
                $encontrada = false;
                foreach ($caminos as $origen => $camino) {
                    if ($camino === [] || ($saldos[$origen] ?? '0') === '0') {
                        continue;
                    }
                    $faltan = $this->conversiones->restar($necesarias, $saldos[$destino] ?? '0');
                    $ratioFinal = $this->conversiones->unidadesDestino($unidades[$origen]['factor'], $unidades[$destino]['factor']);
                    $abrir = $this->conversiones->presentacionesParaCubrir($faltan, $ratioFinal);
                    if (BigInteger::of($abrir)->isGreaterThan($saldos[$origen])) {
                        $abrir = $saldos[$origen];
                    }
                    $inmediata = $unidades[$origen]['destino'];
                    $obtenidas = $this->conversiones->cantidadBase($abrir, $this->conversiones->unidadesDestino($unidades[$origen]['factor'], $unidades[$inmediata]['factor']));
                    $saldos[$origen] = $this->conversiones->restar($saldos[$origen], $abrir);
                    $saldos[$inmediata] = $this->conversiones->sumar($saldos[$inmediata] ?? '0', $obtenidas);
                    $acciones[] = ['id_lote' => (string) $lote['id_lote'], 'id_unidad_comercial' => (string) $origen, 'cantidad' => $this->conversiones->cantidadMovimiento($abrir)];
                    $encontrada = true;
                    break;
                }
                if (! $encontrada) {
                    throw ValidationException::withMessages(['inventario' => 'No se puede obtener la presentación solicitada.']);
                }
            }
            $saldos[$destino] = $this->conversiones->restar($saldos[$destino], $necesarias);
            $lote['cantidades'] = $saldos;
            $asignaciones[] = ['id_lote' => (string) $lote['id_lote'], 'cantidad' => $necesarias];
            $pendiente = $this->conversiones->restar($pendiente, $necesarias);
            if ($pendiente === '0') {
                unset($lote);

                return ['aperturas' => $acciones, 'asignaciones' => $asignaciones, 'lotes' => $lotes];
            }
        }
        unset($lote);
        throw ValidationException::withMessages(['cantidad' => 'Existencias insuficientes en lotes vigentes y presentaciones con apertura aprobada.']);
    }

    /** @param list<array{id_unidad_comercial:string,cantidad:string}> $detalles
     * @param  list<int|string>  $permitidas
     */
    public function planificarVenta(Producto $producto, array $detalles, array $permitidas): array
    {
        [$unidades, $lotes] = $this->escenarioVenta($producto);
        $aperturas = [];
        $asignaciones = [];
        foreach ($detalles as $detalle) {
            $plan = $this->simular($lotes, $unidades, $detalle['id_unidad_comercial'], $detalle['cantidad'], $permitidas);
            $lotes = $plan['lotes'];
            array_push($aperturas, ...$plan['aperturas']);
            $asignaciones[$detalle['id_unidad_comercial']] = $plan['asignaciones'];
        }

        return ['aperturas' => $aperturas, 'asignaciones' => $asignaciones];
    }
}
