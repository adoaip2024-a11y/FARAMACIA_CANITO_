<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Venta;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

/**
 * Resumen de solo lectura para el Panel: ventas del día, compras por recibir,
 * productos bajo su stock mínimo y lotes con existencias próximas a vencer.
 */
class PanelResumenService
{
    /** Filas que muestra cada lista del Panel; el total se informa aparte. */
    public const LIMITE_LISTA = 8;

    /** Días hacia adelante que cubre la alerta de vencimientos. */
    public const DIAS_VENCIMIENTO = 90;

    /**
     * @return array{
     *     hoy: CarbonImmutable,
     *     ventas: array{cantidad: int, total: string, cobros: list<array{metodo: string, pagos: int, monto: string}>},
     *     compras: array{total: int, lista: Collection<int, Compra>},
     *     stockBajo: array{total: int, lista: list<array{producto: Producto, disponible: string, minimo: string, faltan: string}>},
     *     vencimientos: array{tramos: array{vencidos: int, hasta30: int, hasta60: int, hasta90: int}, total: int, lista: list<array{lote: Lote, dias: int, nivel: string}>}
     * }
     */
    public function resumen(): array
    {
        $hoy = CarbonImmutable::now('America/La_Paz')->startOfDay();

        return [
            'hoy' => $hoy,
            'ventas' => $this->ventasDelDia($hoy),
            'compras' => $this->comprasPorRecibir(),
            'stockBajo' => $this->stockBajo($hoy),
            'vencimientos' => $this->vencimientos($hoy),
        ];
    }

    /**
     * Ventas confirmadas con fecha de hoy y lo cobrado por cada método de pago.
     * Los importes se suman con BigDecimal para no perder precisión.
     *
     * @return array{cantidad: int, total: string, cobros: list<array{metodo: string, pagos: int, monto: string}>}
     */
    private function ventasDelDia(CarbonImmutable $hoy): array
    {
        $fecha = $hoy->toDateString();
        $montos = Venta::query()->toBase()->where('estado', 'CONFIRMADA')->where('fecha', $fecha)->pluck('monto_total');
        $total = BigDecimal::zero();
        foreach ($montos as $monto) {
            $total = $total->plus((string) $monto);
        }

        $pagos = (new Venta)->getConnection()->table('detalle_pago as dp')
            ->join('venta as v', 'v.id_venta', '=', 'dp.id_venta')
            ->join('tipo_pago as tp', 'tp.id_tipo_pago', '=', 'dp.id_tipo_pago')
            ->where('v.estado', 'CONFIRMADA')->where('v.fecha', $fecha)
            ->orderBy('tp.nombre')->orderBy('tp.id_tipo_pago')
            ->get(['tp.id_tipo_pago', 'tp.nombre', 'dp.monto']);
        $cobros = [];
        foreach ($pagos as $pago) {
            $clave = (string) $pago->id_tipo_pago;
            $cobros[$clave] ??= ['metodo' => (string) $pago->nombre, 'pagos' => 0, 'monto' => BigDecimal::zero()];
            $cobros[$clave]['pagos']++;
            $cobros[$clave]['monto'] = $cobros[$clave]['monto']->plus((string) $pago->monto);
        }

        return [
            'cantidad' => $montos->count(),
            'total' => (string) $total->toScale(4),
            'cobros' => array_values(array_map(static fn (array $cobro): array => [...$cobro, 'monto' => (string) $cobro['monto']->toScale(4)], $cobros)),
        ];
    }

    /**
     * Compras en BORRADOR, empezando por la más antigua.
     *
     * @return array{total: int, lista: Collection<int, Compra>}
     */
    private function comprasPorRecibir(): array
    {
        $query = Compra::query()->where('estado', 'BORRADOR');

        return [
            'total' => (clone $query)->count(),
            'lista' => $query->with('proveedor')->orderBy('fecha')->orderBy('id_compra')->limit(self::LIMITE_LISTA)->get(),
        ];
    }

    /**
     * Productos activos con stock mínimo cuyo stock utilizable, en unidades base, no lo alcanza.
     * Utilizable sigue la regla de inventario: lote ACTIVO, no vencido y con fecha si el producto la exige.
     *
     * @return array{total: int, lista: list<array{producto: Producto, disponible: string, minimo: string, faltan: string}>}
     */
    private function stockBajo(CarbonImmutable $hoy): array
    {
        $disponible = $this->stockUtilizable($hoy->toDateString());
        $query = Producto::query()->where('producto.estado', 'ACTIVO')->where('producto.stock_minimo', '>', 0)
            ->where($disponible, '<', new Expression('producto.stock_minimo'));
        $total = (clone $query)->count();
        $productos = $query->select('producto.*')->selectSub($disponible, 'stock_utilizable')->with('unidadBase')
            ->orderBy('stock_utilizable')->orderBy('producto.nombre')->orderBy('producto.id_producto')->limit(self::LIMITE_LISTA)->get();

        $lista = [];
        foreach ($productos as $producto) {
            $actual = BigInteger::of((string) $producto->getAttribute('stock_utilizable'));
            $minimo = BigInteger::of((string) $producto->stock_minimo);
            $lista[] = ['producto' => $producto, 'disponible' => (string) $actual, 'minimo' => (string) $minimo, 'faltan' => (string) $minimo->minus($actual)];
        }

        return ['total' => $total, 'lista' => $lista];
    }

    /** Suma de unidades base utilizables por producto, correlacionada con la fila de `producto`. */
    private function stockUtilizable(string $hoy): QueryBuilder
    {
        return Lote::query()->toBase()->selectRaw('COALESCE(SUM(lote.cantidad_disponible), 0)')
            ->whereColumn('lote.id_producto', 'producto.id_producto')
            ->where('lote.estado', 'ACTIVO')
            ->where(static fn (QueryBuilder $q): QueryBuilder => $q->whereNull('lote.fecha_vencimiento')->orWhere('lote.fecha_vencimiento', '>=', $hoy))
            ->where(static fn (QueryBuilder $q): QueryBuilder => $q->where('producto.requiere_vencimiento', 0)->orWhereNotNull('lote.fecha_vencimiento'));
    }

    /**
     * Lotes con existencias que ya vencieron o vencen dentro de los próximos 90 días,
     * agrupados en tramos (vencidos, 0–30, 31–60 y 61–90 días) y listados por fecha.
     *
     * @return array{tramos: array{vencidos: int, hasta30: int, hasta60: int, hasta90: int}, total: int, lista: list<array{lote: Lote, dias: int, nivel: string}>}
     */
    private function vencimientos(CarbonImmutable $hoy): array
    {
        $query = Lote::query()->where('cantidad_disponible', '>', 0)->whereNotNull('fecha_vencimiento')
            ->where('fecha_vencimiento', '<=', $hoy->addDays(self::DIAS_VENCIMIENTO)->toDateString());

        $tramos = ['vencidos' => 0, 'hasta30' => 0, 'hasta60' => 0, 'hasta90' => 0];
        foreach ((clone $query)->toBase()->pluck('fecha_vencimiento') as $fecha) {
            $tramos[$this->tramo($this->dias($hoy, (string) $fecha))]++;
        }

        $lotes = $query->with(['producto.unidadBase', 'posicion.fila.estante'])
            ->orderBy('fecha_vencimiento')->orderBy('id_lote')->limit(self::LIMITE_LISTA)->get();
        $lista = [];
        foreach ($lotes as $lote) {
            $dias = $this->dias($hoy, $lote->fecha_vencimiento->toDateString());
            $lista[] = ['lote' => $lote, 'dias' => $dias, 'nivel' => $this->tramo($dias)];
        }

        return ['tramos' => $tramos, 'total' => array_sum($tramos), 'lista' => $lista];
    }

    /** Días desde hoy hasta la fecha de vencimiento; negativo si ya venció. */
    private function dias(CarbonImmutable $hoy, string $fecha): int
    {
        return (int) round($hoy->diffInDays(CarbonImmutable::parse(substr($fecha, 0, 10), 'America/La_Paz')->startOfDay(), false));
    }

    private function tramo(int $dias): string
    {
        return match (true) {
            $dias < 0 => 'vencidos',
            $dias <= 30 => 'hasta30',
            $dias <= 60 => 'hasta60',
            default => 'hasta90',
        };
    }
}
