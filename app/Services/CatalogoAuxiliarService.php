<?php

namespace App\Services;

use App\Models\Categoria;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Umedida;
use App\Support\BusquedaLiteral;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CatalogoAuxiliarService
{
    /** @return Builder<Categoria> */
    public function categorias(?string $buscar = null, string $estado = Categoria::ACTIVE_STATUS): Builder
    {
        if (! in_array($estado, [Categoria::ACTIVE_STATUS, Categoria::INACTIVE_STATUS], true)) {
            throw new InvalidArgumentException('El estado debe ser ACTIVO o INACTIVO.');
        }

        $query = $this->categoriasParaFiltro()->where('estado', $estado);

        return $this->aplicarBusqueda($query, ['nombre', 'descripcion'], $buscar);
    }

    /** @return Builder<Categoria> */
    public function categoriasParaFiltro(): Builder
    {
        return Categoria::query()->select(['id_categoria', 'nombre', 'descripcion', 'estado'])
            ->orderBy('nombre')->orderBy('id_categoria');
    }

    /** @return array{categorias: Collection<int, Categoria>, formas: Collection<int, FormaFarmaceutica>} */
    public function filtrosProductos(): array
    {
        return ['categorias' => $this->categoriasParaFiltro()->get(), 'formas' => $this->formasFarmaceuticas()->get()];
    }

    /** @return array{categorias: Collection<int, Categoria>, formas: Collection<int, FormaFarmaceutica>, medidas: Collection<int, Umedida>} */
    public function formularioProductos(?Producto $producto = null): array
    {
        $categorias = $this->categoriasParaFiltro()->where(static function (Builder $query) use ($producto): void {
            $query->where('estado', Categoria::ACTIVE_STATUS);
            if ($producto !== null) {
                $query->orWhere('id_categoria', $producto->id_categoria);
            }
        });

        return [
            'categorias' => $categorias->get(),
            'formas' => $this->formasFarmaceuticas()->get(),
            'medidas' => $this->medidas()->get(),
        ];
    }

    /** @return Builder<FormaFarmaceutica> */
    public function formasFarmaceuticas(?string $buscar = null): Builder
    {
        $query = FormaFarmaceutica::query()
            ->select(['id_forma_farmaceutica', 'nombre', 'descripcion'])
            ->orderBy('nombre')->orderBy('id_forma_farmaceutica');

        return $this->aplicarBusqueda($query, ['nombre', 'descripcion'], $buscar);
    }

    /** @return Builder<Umedida> */
    public function medidas(?string $buscar = null): Builder
    {
        $query = Umedida::query()->select(['id_medida', 'nombre', 'sigla'])
            ->orderBy('nombre')->orderBy('id_medida');

        return $this->aplicarBusqueda($query, ['nombre', 'sigla'], $buscar);
    }

    public function catalogosDeProducto(int|string $idProducto): Producto
    {
        return Producto::query()
            ->select(['id_producto', 'id_categoria', 'id_forma_farmaceutica', 'id_medida'])
            ->with([
                'categoria:id_categoria,nombre,descripcion,estado',
                'formaFarmaceutica:id_forma_farmaceutica,nombre,descripcion',
                'medida:id_medida,nombre,sigla',
            ])
            ->findOrFail($idProducto);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columnas
     * @return Builder<TModel>
     */
    private function aplicarBusqueda(Builder $query, array $columnas, ?string $buscar): Builder
    {
        $buscar = trim($buscar ?? '');
        if ($buscar === '') {
            return $query;
        }

        $patron = BusquedaLiteral::patron($buscar);

        return $query->where(function (Builder $nested) use ($columnas, $patron): void {
            foreach ($columnas as $columna) {
                $nombre = $nested->getQuery()->getGrammar()->wrap($nested->getModel()->qualifyColumn($columna));
                $nested->orWhereRaw($nombre." LIKE ? ESCAPE '!'", [$patron]);
            }
        });
    }
}
