<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Models\Venta;
use App\Support\BusquedaLiteral;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class VentaConsultaService
{
    public function __construct(private readonly PoliticaPresentacionService $politica, private readonly InventarioMatrizService $matriz,
        private readonly InventarioFifoService $lotes, private readonly ImporteCompraService $importes) {}

    /** @return Builder<Venta> */
    private function ventasVisibles(User $usuario): Builder
    {
        abort_unless($usuario->puedeOperarVentas(), 403);

        return $usuario->isAdministrator() ? Venta::query() : Venta::query()->whereBelongsTo($usuario, 'usuario');
    }

    public function listar(User $usuario, array $filtros, int $pagina = 1): LengthAwarePaginator
    {
        $query = $this->ventasVisibles($usuario)->with('cliente')->withCount('detalles')->orderByDesc('fecha')->orderByDesc('hora')->orderByDesc('id_venta');
        if (! empty($filtros['buscar'])) {
            $patron = BusquedaLiteral::patron($filtros['buscar']);
            $query->where(static fn (Builder $q): Builder => $q->whereRaw("nro_comprobante LIKE ? ESCAPE '!'", [$patron])
                ->orWhereHas('cliente', static fn (Builder $c): Builder => $c->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("ci LIKE ? ESCAPE '!'", [$patron])));
        }
        foreach (['estado', 'id_cliente'] as $campo) {
            if (! empty($filtros[$campo])) {
                $query->where($campo, $filtros[$campo]);
            }
        }
        foreach (['desde' => '>=', 'hasta' => '<='] as $campo => $operador) {
            if (! empty($filtros[$campo])) {
                $query->where('fecha', $operador, $filtros[$campo]);
            }
        }

        return $query->paginate(25, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(User $usuario, int|string $id): array
    {
        $venta = $this->ventasVisibles($usuario)->with(['cliente', 'usuario:id_usuario,login', 'detalles.unidadComercial.producto',
            'detalles.asignacionesLote.lote', 'pagos.tipoPago'])->findOrFail($id);
        $movimientos = $venta->getConnection()->table('movimiento_presentacion')->where('id_venta', $id)->orderBy('id_movimiento_presentacion')->get();

        return compact('venta', 'movimientos');
    }

    /** Venta con lo que muestra su comprobante: cliente, empleado que la registró, productos con sus lotes y pagos, en orden de registro. */
    public function comprobante(User $usuario, int|string $id): Venta
    {
        return $this->ventasVisibles($usuario)->with([
            'cliente',
            'usuario.empleado',
            'detalles' => static fn (HasMany $q): HasMany => $q->orderBy('id_detalle_venta'),
            'detalles.unidadComercial.producto',
            'detalles.asignacionesLote' => static fn (HasMany $q): HasMany => $q->orderBy('id_detalle_venta_lote'),
            'detalles.asignacionesLote.lote',
            'pagos' => static fn (HasMany $q): HasMany => $q->orderBy('id_detalle_pago'),
            'pagos.tipoPago',
        ])->findOrFail($id);
    }

    public function validarPresentacion(Producto $producto, UnidadComercial $unidad): void
    {
        if ((string) $producto->getKey() !== (string) $unidad->id_producto || $producto->estado !== 'ACTIVO'
            || $unidad->estado !== 'ACTIVO' || ! $unidad->habilitada_venta) {
            throw ValidationException::withMessages(['presentacion' => 'El producto y la presentación deben estar activos y habilitados para venta.']);
        }
        $base = $producto->unidadesComerciales->firstWhere('es_unidad_base', true);
        $regla = $base === null ? null : $this->politica->clasificacion($producto, $unidad, $base);
        if ($regla === null || ! in_array('venta', $regla['operaciones'], true)) {
            throw ValidationException::withMessages(['politica' => 'La presentación no tiene una clasificación de venta aprobada.']);
        }
        if ($unidad->precio_venta === null || $this->importes->importe($unidad->precio_venta, 'precio_unitario') === '0.0000') {
            throw ValidationException::withMessages(['precio_unitario' => 'La presentación debe tener un precio de venta positivo.']);
        }
    }

    public function aperturasPermitidas(Producto $producto): array
    {
        $base = $producto->unidadesComerciales->firstWhere('es_unidad_base', true);
        $ids = [];
        foreach ($producto->unidadesComerciales as $u) {
            $regla = $base === null ? null : $this->politica->clasificacion($producto, $u, $base);
            if ($regla !== null && $regla['permite_fraccionamiento']) {
                $ids[] = (string) $u->getKey();
            }
        }

        return $ids;
    }

    public function presentaciones(string $buscar): array
    {
        $q = UnidadComercial::query()->where('estado', 'ACTIVO')->where('habilitada_venta', 1)
            ->whereHas('producto', static fn (Builder $p): Builder => $p->where('estado', 'ACTIVO'))
            ->with(['producto.unidadesComerciales', 'producto.lotes.existenciasPresentacion']);
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $q->where(static fn (Builder $u): Builder => $u->where('cod_barra', trim($buscar))->orWhereHas('producto',
                static fn (Builder $p): Builder => $p->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("concentracion LIKE ? ESCAPE '!'", [$patron])));
        }
        $resultado = [];
        foreach ($q->orderBy('id_producto')->orderBy('factor_conversion_base')->orderBy('id_unidad_comercial')->limit(100)->get() as $u) {
            try {
                $this->validarPresentacion($u->producto, $u);
                $this->matriz->verificarCompleta($u->producto);
                $aperturas = $this->lotes->aperturasNecesarias($u->producto, $u, '1', $this->aperturasPermitidas($u->producto));
            } catch (ValidationException) {
                continue;
            }
            $fisicas = BigInteger::zero();
            foreach ($this->lotes->lotesVigentes($u->producto) as $lote) {
                $fisicas = $fisicas->plus($lote->existenciasPresentacion->firstWhere('id_unidad_comercial', $u->getKey())?->cantidad ?? '0');
            }
            $resultado[] = ['id' => (string) $u->getKey(), 'nombre' => $u->producto->nombre.' · '.$u->producto->concentracion,
                'presentacion' => $u->nombre, 'factor' => (string) $u->factor_conversion_base, 'precio_unitario' => $u->precio_venta,
                'stock_directo' => (string) $fisicas, 'requiere_apertura' => $aperturas !== []];
            if (count($resultado) === 30) {
                break;
            }
        }

        return $resultado;
    }

    public function seleccionadas(array $ids): array
    {
        return UnidadComercial::query()->with('producto')->whereIn('id_unidad_comercial', $ids)->get()->mapWithKeys(static fn (UnidadComercial $u): array => [(string) $u->getKey() => [
            'id' => (string) $u->getKey(), 'nombre' => $u->producto->nombre.' · '.$u->producto->concentracion, 'presentacion' => $u->nombre,
            'precio_unitario' => $u->precio_venta, 'factor' => (string) $u->factor_conversion_base]])->all();
    }
}
