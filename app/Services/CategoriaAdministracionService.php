<?php

namespace App\Services;

use App\Models\Categoria;
use App\Models\User;
use App\Support\BusquedaLiteral;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class CategoriaAdministracionService
{
    public function __construct(private readonly CatalogoAuxiliarService $catalogos) {}

    /** @return Builder<Categoria> */
    public function consulta(string $buscar = '', ?string $estado = null): Builder
    {
        $query = $this->catalogos->categoriasParaFiltro()->withCount('productos');
        if ($estado !== null) {
            $query->where('estado', $estado);
        }
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static function (Builder $nested) use ($patron): void {
                $nested->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("descripcion LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        return $query;
    }

    public function listar(string $buscar = '', ?string $estado = null, int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        return $this->consulta($buscar, $estado)->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $id): Categoria
    {
        return Categoria::query()->withCount('productos')->findOrFail($id);
    }

    /** @param array{nombre: string, descripcion?: string|null, estado: string} $datos */
    public function guardar(array $datos, User $actor, int|string|null $id = null): Categoria
    {
        $this->autorizar($actor);

        return $this->conExclusion(function () use ($datos, $id): Categoria {
            $categoria = $id === null ? new Categoria : Categoria::query()->lockForUpdate()->findOrFail($id);
            $nombre = trim($datos['nombre']);
            $duplicado = Categoria::query()->whereRaw('TRIM(nombre) = ?', [$nombre]);
            if ($id !== null) {
                $duplicado->where('id_categoria', '<>', $categoria->getKey());
            }
            if ($duplicado->lockForUpdate()->first(['id_categoria']) !== null) {
                throw ValidationException::withMessages(['nombre' => 'Ya existe una categoría con este nombre.']);
            }
            $categoria->nombre = $nombre;
            $descripcion = isset($datos['descripcion']) ? trim($datos['descripcion']) : null;
            $categoria->descripcion = $descripcion === '' ? null : $descripcion;
            $categoria->estado = $datos['estado'];
            if (! $categoria->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo guardar la categoría.']);
            }

            return $categoria;
        });
    }

    public function eliminar(int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        $this->conExclusion(function () use ($id): void {
            $categoria = Categoria::query()->lockForUpdate()->findOrFail($id);
            if ($categoria->productos()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Esta categoría tiene productos asociados. Puedes desactivarla, pero no eliminarla.']);
            }
            if (! $categoria->delete()) {
                throw ValidationException::withMessages(['eliminar' => 'No se pudo eliminar la categoría.']);
            }
        });
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
    }

    /** The existing schema has no UNIQUE(nombre); hold this mutex through the outer commit or rollback. */
    private function conExclusion(Closure $operacion): mixed
    {
        $connection = (new Categoria)->getConnection();

        return $connection->transaction(function () use ($connection, $operacion): mixed {
            $pdo = $connection->getPdo();
            $nombre = 'canito:categorias:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 32);
            $statement = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $statement->execute([$nombre]);
            if ((int) $statement->fetchColumn() !== 1) {
                throw ValidationException::withMessages(['guardar' => 'Otra operación está modificando las categorías. Inténtalo de nuevo cuando termine.']);
            }
            $liberado = false;
            $liberar = static function () use ($pdo, $nombre, &$liberado): void {
                if (! $liberado) {
                    $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $release->execute([$nombre]);
                    $liberado = true;
                }
            };
            $connection->afterCommit($liberar);
            $connection->afterRollBack($liberar);

            return $operacion();
        });
    }
}
