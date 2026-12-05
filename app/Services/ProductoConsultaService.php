<?php

namespace App\Services;

use App\Models\Producto;
use App\Support\BusquedaLiteral;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use InvalidArgumentException;

class ProductoConsultaService
{
    /**
     * @param  array{buscar?: ?string, cod_barra?: ?string, id_categoria?: int|string|null, id_forma_farmaceutica?: int|string|null, estado?: ?string}  $filtros
     * @return Builder<Producto>
     */
    public function consulta(array $filtros = []): Builder
    {
        $query = Producto::query()->with([
            'categoria:id_categoria,nombre,estado',
            'formaFarmaceutica:id_forma_farmaceutica,nombre',
            'medida:id_medida,nombre,sigla',
            'unidadBase:id_unidad_comercial,id_producto,nombre,sigla,factor_conversion_base,es_unidad_base,estado',
            'unidadesComerciales' => static fn (HasMany $unidades): HasMany => $unidades
                ->orderByDesc('es_unidad_base')->orderBy('factor_conversion_base')->orderBy('id_unidad_comercial'),
        ])->orderBy('producto.nombre')->orderBy('producto.id_producto');

        $buscar = trim($filtros['buscar'] ?? '');
        if ($buscar !== '') {
            $patron = BusquedaLiteral::patron($buscar);
            $query->where(static function (Builder $text) use ($patron, $buscar): void {
                $text->whereRaw("producto.nombre LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("producto.concentracion LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereHas('unidadesComerciales', static fn (Builder $unidades): Builder => $unidades->where('cod_barra', $buscar));
            });
        }

        $codigo = trim($filtros['cod_barra'] ?? '');
        if ($codigo !== '') {
            $query->whereHas('unidadesComerciales', static fn (Builder $unidades): Builder => $unidades->where('cod_barra', $codigo));
        }

        foreach (['id_categoria', 'id_forma_farmaceutica'] as $columna) {
            if (isset($filtros[$columna])) {
                $query->where('producto.'.$columna, $filtros[$columna]);
            }
        }

        if (isset($filtros['estado'])) {
            if (! in_array($filtros['estado'], [Producto::ACTIVE_STATUS, Producto::INACTIVE_STATUS], true)) {
                throw new InvalidArgumentException('El estado debe ser ACTIVO o INACTIVO.');
            }
            $query->where('producto.estado', $filtros['estado']);
        }

        return $query;
    }

    /**
     * @param  array{buscar?: ?string, cod_barra?: ?string, id_categoria?: int|string|null, id_forma_farmaceutica?: int|string|null, estado?: ?string}  $filtros
     * @return LengthAwarePaginator<int, Producto>
     */
    public function listar(array $filtros = [], int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        if ($porPagina < 1 || $porPagina > 100 || $pagina < 1 || $pagina > 100000) {
            throw new InvalidArgumentException('Paginación fuera de los límites permitidos.');
        }

        return $this->consulta($filtros)->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $idProducto): Producto
    {
        return $this->consulta()->findOrFail($idProducto);
    }
}
