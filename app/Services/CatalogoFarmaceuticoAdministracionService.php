<?php

namespace App\Services;

use App\Models\FormaFarmaceutica;
use App\Models\Umedida;
use App\Models\User;
use App\Support\CatalogoFarmaceutico;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class CatalogoFarmaceuticoAdministracionService
{
    public function __construct(private readonly CatalogoAuxiliarService $catalogos) {}

    /** @return LengthAwarePaginator<int, FormaFarmaceutica|Umedida> */
    public function listar(CatalogoFarmaceutico $catalogo, ?string $buscar, int $porPagina, int $pagina): LengthAwarePaginator
    {
        $query = match ($catalogo) {
            CatalogoFarmaceutico::Forma => $this->catalogos->formasFarmaceuticas($buscar),
            CatalogoFarmaceutico::Medida => $this->catalogos->medidas($buscar),
        };

        return $query->withCount('productos')->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(CatalogoFarmaceutico $catalogo, string $id): FormaFarmaceutica|Umedida
    {
        return $catalogo->modelo()->newQuery()->withCount('productos')->findOrFail($id);
    }

    /** @param array{nombre: string, descripcion?: string|null, sigla?: string} $datos Campos validados. */
    public function guardar(CatalogoFarmaceutico $catalogo, array $datos, User $actor, ?string $id = null): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }

        $modelo = $catalogo->modelo();
        $connection = $modelo->getConnection();
        $connection->transaction(function () use ($catalogo, $connection, $modelo, $datos, $id): void {
            $this->bloquearEscrituras($connection, $modelo->getTable());
            $registro = $id === null ? $modelo : $modelo->newQuery()->lockForUpdate()->findOrFail($id);
            $campos = ['nombre' => 'Ya existe una '.$catalogo->nombre().' con este nombre.'];
            if ($catalogo === CatalogoFarmaceutico::Medida) {
                $campos['sigla'] = 'Ya existe una unidad de medida con esta sigla.';
            }

            $errores = [];
            foreach ($campos as $campo => $mensaje) {
                $query = $modelo->newQuery()->whereRaw("LOWER(TRIM({$campo})) = LOWER(?)", [$datos[$campo]]);
                if ($registro->exists) {
                    $query->whereKeyNot($registro->getKey());
                }
                if ($query->lockForUpdate()->first([$modelo->getKeyName()]) !== null) {
                    $errores[$campo] = $mensaje;
                }
            }
            if ($errores !== []) {
                throw ValidationException::withMessages($errores);
            }

            if (! $registro->fill($datos)->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo guardar el registro.']);
            }
        });
    }

    /** El esquema no tiene UNIQUE de nombre o sigla. El bloqueo se conserva hasta el cierre de la transacción. */
    private function bloquearEscrituras(Connection $connection, string $tabla): void
    {
        $pdo = $connection->getPdo();
        $nombre = 'canito:catalogos:'.substr(hash('sha256', $connection->getDatabaseName().':'.$tabla), 0, 32);
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $statement->execute([$nombre]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw ValidationException::withMessages(['guardar' => 'Otra operación está modificando este catálogo. Inténtalo de nuevo cuando termine.']);
        }

        $liberar = static function () use ($pdo, $nombre): void {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $statement->execute([$nombre]);
        };
        $connection->afterCommit($liberar);
        $connection->afterRollBack($liberar);
    }
}
