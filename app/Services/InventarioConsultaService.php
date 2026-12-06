<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Posicion;
use App\Models\Producto;
use App\Support\BusquedaLiteral;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;

class InventarioConsultaService
{
    public function __construct(
        private readonly ProductoConsultaService $productos,
        private readonly InventarioFifoService $fifo,
        private readonly ConversionPresentacionService $conversiones,
    ) {}

    public function listar(array $filtros, int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        $query = $this->productos->consulta($filtros)->with('lotes.existenciasPresentacion');
        if (($filtros['solo_con_stock'] ?? '1') === '1' || ! empty($filtros['vencimiento']) || ! empty($filtros['buscar_lote']) || ! empty($filtros['estado_lote'])) {
            $query->whereHas('lotes', function (Builder $lotes) use ($filtros): void {
                if (($filtros['solo_con_stock'] ?? '1') === '1') {
                    $lotes->whereHas('existenciasPresentacion', static fn (Builder $e): Builder => $e->where('cantidad', '>', 0));
                }
                if (! empty($filtros['buscar_lote'])) {
                    $lotes->whereRaw("codigo_lote LIKE ? ESCAPE '!'", [BusquedaLiteral::patron($filtros['buscar_lote'])]);
                }
                if (! empty($filtros['estado_lote'])) {
                    $lotes->where('estado', $filtros['estado_lote']);
                }
                $hoy = CarbonImmutable::now('America/La_Paz')->toDateString();
                match ($filtros['vencimiento'] ?? '') {
                    'vencidos' => $lotes->where('fecha_vencimiento', '<', $hoy),
                    'proximos' => $lotes->whereBetween('fecha_vencimiento', [$hoy, CarbonImmutable::now('America/La_Paz')->addDays(30)->toDateString()]),
                    'vigentes' => $lotes->where(static fn (Builder $q): Builder => $q->whereNull('fecha_vencimiento')->orWhere('fecha_vencimiento', '>=', $hoy)),
                    'sin_fecha' => $lotes->whereNull('fecha_vencimiento'),
                    default => null,
                };
            });
        }

        return $query->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function producto(int|string $id): Producto
    {
        $producto = $this->productos->detalle($id);
        $producto->setRelation('lotes', $this->fifo->consultaLotes($id)->with(['existenciasPresentacion', 'posicion.fila.estante'])->get());

        return $producto;
    }

    public function lote(int|string $producto, int|string $lote): array
    {
        $p = $this->producto($producto);
        $l = $p->lotes->first(static fn (Lote $row): bool => (string) $row->getKey() === (string) $lote);
        abort_if($l === null, 404);

        return ['producto' => $p, 'lote' => $l, 'resumen' => $this->resumen($p)];
    }

    public function resumen(Producto $producto): array
    {
        $unidades = $producto->unidadesComerciales->keyBy('id_unidad_comercial');
        $fisico = BigInteger::zero();
        $registrado = BigInteger::zero();
        $vigente = BigInteger::zero();
        $presentaciones = [];
        $lotes = [];
        foreach ($unidades as $unidad) {
            $presentaciones[(string) $unidad->getKey()] = ['unidad' => $unidad, 'cantidad' => '0', 'equivalencia' => '0'];
        }
        foreach ($producto->lotes as $lote) {
            $total = BigInteger::zero();
            foreach ($lote->existenciasPresentacion as $existencia) {
                $id = (string) $existencia->id_unidad_comercial;
                $equivalencia = $this->conversiones->cantidadBase($existencia->cantidad, $unidades->get($id)->factor_conversion_base);
                $total = $total->plus($equivalencia);
                $presentaciones[$id]['cantidad'] = (string) BigInteger::of($presentaciones[$id]['cantidad'])->plus($existencia->cantidad);
                $presentaciones[$id]['equivalencia'] = (string) BigInteger::of($presentaciones[$id]['equivalencia'])->plus($equivalencia);
            }
            $vencido = $lote->fecha_vencimiento !== null && $lote->fecha_vencimiento->toDateString() < CarbonImmutable::now('America/La_Paz')->toDateString();
            $utilizable = $lote->estado === 'ACTIVO' && ! $vencido && (! $producto->requiere_vencimiento || $lote->fecha_vencimiento !== null);
            $lotes[(string) $lote->getKey()] = ['fisico' => (string) $total, 'cuadra' => $total->isEqualTo($lote->cantidad_disponible),
                'vencido' => $vencido, 'vigente' => $utilizable];
            $fisico = $fisico->plus($total);
            $registrado = $registrado->plus($lote->cantidad_disponible);
            if ($utilizable && $producto->estado === 'ACTIVO') {
                $vigente = $vigente->plus($total);
            }
        }

        return ['fisico' => (string) $fisico, 'registrado' => (string) $registrado, 'vigente' => (string) $vigente,
            'cuadra' => $fisico->isEqualTo($registrado) && count(array_filter($lotes, static fn (array $l): bool => ! $l['cuadra'])) === 0,
            'presentaciones' => $presentaciones, 'lotes' => $lotes];
    }

    public function movimientos(array $filtros = [], int $pagina = 1): LengthAwarePaginator
    {
        $query = (new Producto)->getConnection()->table('movimiento_presentacion as m')->join('usuario as u', 'u.id_usuario', '=', 'm.id_usuario')
            ->select(['m.*', 'u.login as usuario_login'])->orderByDesc('m.fecha')->orderByDesc('m.id_movimiento_presentacion');
        if (! empty($filtros['tipo'])) {
            $query->where('m.tipo', $filtros['tipo']);
        }
        if (! empty($filtros['id_producto']) || ! empty($filtros['id_lote'])) {
            $query->whereExists(static function (QueryBuilder $q) use ($filtros): void {
                $q->selectRaw('1')->from('detalle_movimiento_presentacion as d')->join('existencia_presentacion as e', 'e.id_existencia_presentacion', '=', 'd.id_existencia_presentacion')
                    ->whereColumn('d.id_movimiento_presentacion', 'm.id_movimiento_presentacion');
                if (! empty($filtros['id_producto'])) {
                    $q->where('e.id_producto', $filtros['id_producto']);
                }
                if (! empty($filtros['id_lote'])) {
                    $q->where('e.id_lote', $filtros['id_lote']);
                }
            });
        }
        foreach (['desde' => '>=', 'hasta' => '<'] as $campo => $operador) {
            if (! empty($filtros[$campo])) {
                $fecha = CarbonImmutable::parse($filtros[$campo], 'America/La_Paz')->startOfDay();
                if ($campo === 'hasta') {
                    $fecha = $fecha->addDay();
                }
                $query->where('m.fecha', $operador, $fecha->utc()->format('Y-m-d H:i:s'));
            }
        }

        return $query->paginate(25, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function movimiento(int|string $id): array
    {
        $db = (new Producto)->getConnection();
        $movimiento = $db->table('movimiento_presentacion as m')->join('usuario as u', 'u.id_usuario', '=', 'm.id_usuario')
            ->where('m.id_movimiento_presentacion', $id)->first(['m.*', 'u.login as usuario_login']);
        abort_if($movimiento === null, 404);
        $detalles = $db->table('detalle_movimiento_presentacion as d')->join('existencia_presentacion as e', 'e.id_existencia_presentacion', '=', 'd.id_existencia_presentacion')
            ->join('unidad_comercial as uc', 'uc.id_unidad_comercial', '=', 'e.id_unidad_comercial')
            ->join('lote as l', 'l.id_lote', '=', 'e.id_lote')->join('producto as p', 'p.id_producto', '=', 'e.id_producto')
            ->where('d.id_movimiento_presentacion', $id)->orderBy('d.id_detalle_movimiento_presentacion')
            ->get(['d.*', 'e.id_producto', 'e.id_lote', 'e.id_unidad_comercial', 'p.nombre as producto_nombre',
                'uc.nombre as presentacion_nombre', 'uc.factor_conversion_base', 'l.codigo_lote']);
        $equivalencias = [];
        foreach ($detalles as $detalle) {
            $negativo = str_starts_with($detalle->cantidad, '-');
            $equivalencias[$detalle->id_detalle_movimiento_presentacion] = ($negativo ? '-' : '+').$this->conversiones->cantidadBase(ltrim($detalle->cantidad, '-'), $detalle->factor_conversion_base);
        }

        return compact('movimiento', 'detalles', 'equivalencias');
    }

    /**
     * Posiciones disponibles para ubicar lotes, ordenadas por estante, fila y posición.
     *
     * @return list<object{id_posicion: int, codigo: string, descripcion: ?string, fila_codigo: string, estante_codigo: string, etiqueta: string}>
     */
    public function posiciones(): array
    {
        return (new Producto)->getConnection()->table('posicion as p')
            ->join('fila as f', 'f.id_fila', '=', 'p.id_fila')->join('estante as e', 'e.id_estante', '=', 'f.id_estante')
            ->orderBy('e.codigo')->orderBy('e.id_estante')->orderBy('f.codigo')->orderBy('f.id_fila')->orderBy('p.codigo')->orderBy('p.id_posicion')
            ->get(['p.id_posicion', 'p.codigo', 'p.descripcion', 'f.codigo as fila_codigo', 'e.codigo as estante_codigo'])
            ->each(static function (object $posicion): void {
                $posicion->etiqueta = Posicion::etiqueta($posicion->estante_codigo, $posicion->fila_codigo, $posicion->codigo);
            })->all();
    }
}
