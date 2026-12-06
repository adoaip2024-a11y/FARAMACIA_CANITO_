<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\UnidadComercial;
use App\Support\BusquedaLiteral;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class CompraConsultaService
{
    public function __construct(private readonly PoliticaPresentacionService $politica) {}

    public function listar(array $filtros = [], int $pagina = 1): LengthAwarePaginator
    {
        $q = Compra::query()->with('proveedor')->withCount('detalles')->orderByDesc('fecha')->orderByDesc('id_compra');
        if (! empty($filtros['buscar'])) {
            $patron = BusquedaLiteral::patron($filtros['buscar']);
            $q->where(static fn (Builder $b): Builder => $b->whereRaw("nro_documento LIKE ? ESCAPE '!'", [$patron])
                ->orWhereHas('proveedor', static fn (Builder $p): Builder => $p->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])));
        }
        foreach (['estado', 'id_proveedor'] as $campo) {
            if (! empty($filtros[$campo])) {
                $q->where($campo, $filtros[$campo]);
            }
        }
        foreach (['desde' => '>=', 'hasta' => '<='] as $campo => $operador) {
            if (! empty($filtros[$campo])) {
                $q->where('fecha', $operador, $filtros[$campo]);
            }
        }

        return $q->paginate(25, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $id): array
    {
        $compra = Compra::query()->with(['proveedor', 'usuario:id_usuario,login',
            'detalles' => static fn (HasMany $d): HasMany => $d->orderBy('id_detalle_compra'),
            'detalles.unidadComercial.producto', 'detalles.lotes.existenciasPresentacion', 'detalles.lotes.posicion.fila.estante'])->findOrFail($id);
        $movimiento = $compra->getConnection()->table('movimiento_presentacion')->where('id_compra', $compra->getKey())->first();

        return compact('compra', 'movimiento');
    }

    public function proveedores(): Collection
    {
        return Proveedor::query()->orderBy('nombre')->orderBy('id_proveedor')->get();
    }

    /** @return list<array{id:string,nombre:string,presentacion:string,factor:string,cod_barra:?string}> */
    public function presentaciones(string $buscar): array
    {
        $query = UnidadComercial::query()->with('producto.unidadesComerciales')->where('estado', 'ACTIVO')->where('habilitada_compra', 1)
            ->whereHas('producto', static fn (Builder $p): Builder => $p->where('estado', 'ACTIVO'));
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static fn (Builder $b): Builder => $b->where('cod_barra', trim($buscar))->orWhereHas('producto',
                static fn (Builder $p): Builder => $p->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("concentracion LIKE ? ESCAPE '!'", [$patron])));
        }
        $resultado = [];
        foreach ($query->orderBy('id_producto')->orderBy('id_unidad_comercial')->limit(100)->get() as $unidad) {
            try {
                $this->validarPresentacion($unidad->producto, $unidad);
            } catch (ValidationException) {
                continue;
            }
            $resultado[] = $this->opcion($unidad);
            if (count($resultado) === 30) {
                break;
            }
        }

        return $resultado;
    }

    /** @param list<int|string> $ids */
    public function seleccionadas(array $ids): array
    {
        return UnidadComercial::query()->with('producto')->whereIn('id_unidad_comercial', $ids)->get()
            ->mapWithKeys(fn (UnidadComercial $u): array => [(string) $u->getKey() => $this->opcion($u)])->all();
    }

    public function validarPresentacion(Producto $producto, UnidadComercial $unidad): void
    {
        if ((string) $unidad->id_producto !== (string) $producto->getKey() || $producto->estado !== 'ACTIVO'
            || $unidad->estado !== 'ACTIVO' || ! $unidad->habilitada_compra) {
            throw ValidationException::withMessages(['presentacion' => 'El producto y la presentación deben estar activos y habilitados para compra.']);
        }
        $base = $producto->unidadesComerciales->firstWhere('es_unidad_base', true);
        $regla = $base === null ? null : $this->politica->clasificacion($producto, $unidad, $base);
        if ($regla === null || ! in_array('compra', $regla['operaciones'], true)) {
            throw ValidationException::withMessages(['politica' => 'La presentación necesita una política de compra explícita y aprobada.']);
        }
    }

    private function opcion(UnidadComercial $unidad): array
    {
        return ['id' => (string) $unidad->getKey(), 'nombre' => $unidad->producto->nombre.' · '.$unidad->producto->concentracion,
            'presentacion' => $unidad->nombre, 'factor' => (string) $unidad->factor_conversion_base, 'cod_barra' => $unidad->cod_barra];
    }
}
