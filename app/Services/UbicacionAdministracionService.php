<?php

namespace App\Services;

use App\Models\Estante;
use App\Models\Fila;
use App\Models\Posicion;
use App\Models\User;
use App\Support\BusquedaLiteral;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Administra la jerarquía física Estante → Fila → Posición en la que se guarda cada lote.
 *
 * Los índices únicos del esquema (uq_est_codigo, uq_fila_codigo y uq_pos_codigo) son la garantía final;
 * la comprobación previa solo ofrece un mensaje claro antes de llegar a ellos.
 */
class UbicacionAdministracionService
{
    /** @return LengthAwarePaginator<int, Estante> */
    public function listarEstantes(string $buscar = '', int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        $query = Estante::query()->withCount(['filas', 'posiciones'])->orderBy('estante.codigo')->orderBy('estante.id_estante');
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static function (Builder $nested) use ($patron): void {
                $nested->whereRaw("estante.codigo LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("estante.ubicacion LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("estante.descripcion LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        return $query->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function estante(int|string $id): Estante
    {
        return Estante::query()->withCount(['filas', 'posiciones'])->with([
            'filas' => static fn (HasMany $filas): HasMany => $filas->withCount('posiciones')->orderBy('codigo')->orderBy('id_fila'),
            'filas.posiciones' => static fn (HasMany $posiciones): HasMany => $posiciones->withCount('lotes')->orderBy('codigo')->orderBy('id_posicion'),
            'filas.posiciones.lotes' => static fn (HasMany $lotes): HasMany => $lotes->where('cantidad_disponible', '>', 0)
                ->with('producto:id_producto,nombre,concentracion')->orderBy('fecha_vencimiento')->orderBy('id_lote'),
        ])->findOrFail($id);
    }

    public function fila(int|string $estante, int|string $id): Fila
    {
        return Fila::query()->with([
            'estante',
            'posiciones' => static fn (HasMany $posiciones): HasMany => $posiciones->orderBy('codigo')->orderBy('id_posicion'),
        ])->withCount('posiciones')->where('id_estante', $estante)->findOrFail($id);
    }

    public function posicion(int|string $estante, int|string $fila, int|string $id): Posicion
    {
        return Posicion::query()->with('fila.estante')->withCount('lotes')->where('id_fila', $fila)
            ->whereHas('fila', static fn (Builder $filas): Builder => $filas->where('id_estante', $estante))
            ->findOrFail($id);
    }

    /** @param array{codigo: string, ubicacion: string, descripcion?: string|null} $datos */
    public function guardarEstante(array $datos, User $actor, int|string|null $id = null): Estante
    {
        $this->autorizar($actor);
        $mensaje = 'Ya existe un estante con este código.';

        return $this->conCodigoUnico($mensaje, function () use ($datos, $id, $mensaje): Estante {
            $estante = $id === null ? new Estante : Estante::query()->lockForUpdate()->findOrFail($id);
            $this->rechazarCodigoRepetido(Estante::query(), $datos['codigo'], $estante, $mensaje);
            $estante->codigo = trim($datos['codigo']);
            $estante->ubicacion = trim($datos['ubicacion']);
            $estante->descripcion = $this->descripcion($datos);
            $this->persistir($estante, 'No se pudo guardar el estante.');

            return $estante;
        });
    }

    /** @param array{codigo: string, descripcion?: string|null} $datos */
    public function guardarFila(int|string $estanteId, array $datos, User $actor, int|string|null $id = null): Fila
    {
        $this->autorizar($actor);
        $mensaje = 'Ya existe una fila con este código en el estante.';

        return $this->conCodigoUnico($mensaje, function () use ($estanteId, $datos, $id, $mensaje): Fila {
            $estante = Estante::query()->lockForUpdate()->findOrFail($estanteId);
            $fila = $id === null ? new Fila : $estante->filas()->lockForUpdate()->findOrFail($id);
            $this->rechazarCodigoRepetido($estante->filas()->getQuery(), $datos['codigo'], $fila, $mensaje);
            $fila->id_estante = $estante->getKey();
            $fila->codigo = trim($datos['codigo']);
            $fila->descripcion = $this->descripcion($datos);
            $this->persistir($fila, 'No se pudo guardar la fila.');

            return $fila;
        });
    }

    /** @param array{codigo: string, descripcion?: string|null} $datos */
    public function guardarPosicion(int|string $estanteId, int|string $filaId, array $datos, User $actor, int|string|null $id = null): Posicion
    {
        $this->autorizar($actor);
        $mensaje = 'Ya existe una posición con este código en la fila.';

        return $this->conCodigoUnico($mensaje, function () use ($estanteId, $filaId, $datos, $id, $mensaje): Posicion {
            $fila = Fila::query()->where('id_estante', $estanteId)->lockForUpdate()->findOrFail($filaId);
            $posicion = $id === null ? new Posicion : $fila->posiciones()->lockForUpdate()->findOrFail($id);
            $this->rechazarCodigoRepetido($fila->posiciones()->getQuery(), $datos['codigo'], $posicion, $mensaje);
            $posicion->id_fila = $fila->getKey();
            $posicion->codigo = trim($datos['codigo']);
            $posicion->descripcion = $this->descripcion($datos);
            $this->persistir($posicion, 'No se pudo guardar la posición.');

            return $posicion;
        });
    }

    public function eliminarEstante(int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        (new Estante)->getConnection()->transaction(function () use ($id): void {
            $estante = Estante::query()->lockForUpdate()->findOrFail($id);
            if ($estante->filas()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Este estante tiene filas registradas. Elimina primero sus filas vacías.']);
            }
            $this->eliminar($estante, 'No se pudo eliminar el estante.');
        });
    }

    public function eliminarFila(int|string $estanteId, int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        (new Fila)->getConnection()->transaction(function () use ($estanteId, $id): void {
            $fila = Fila::query()->where('id_estante', $estanteId)->lockForUpdate()->findOrFail($id);
            if ($fila->posiciones()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Esta fila tiene posiciones registradas. Elimina primero sus posiciones sin lotes.']);
            }
            $this->eliminar($fila, 'No se pudo eliminar la fila.');
        });
    }

    public function eliminarPosicion(int|string $estanteId, int|string $filaId, int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        (new Posicion)->getConnection()->transaction(function () use ($estanteId, $filaId, $id): void {
            $posicion = Posicion::query()->where('id_fila', $filaId)
                ->whereHas('fila', static fn (Builder $filas): Builder => $filas->where('id_estante', $estanteId))
                ->lockForUpdate()->findOrFail($id);
            if ($posicion->lotes()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Esta posición tiene lotes registrados. Se conserva para no perder su historial.']);
            }
            $this->eliminar($posicion, 'No se pudo eliminar la posición.');
        });
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
    }

    /**
     * @template TResultado
     *
     * @param  Closure(): TResultado  $operacion
     * @return TResultado
     */
    private function conCodigoUnico(string $mensaje, Closure $operacion): mixed
    {
        try {
            return (new Estante)->getConnection()->transaction($operacion);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => $mensaje]);
        }
    }

    /** @param Builder<covariant Model> $query */
    private function rechazarCodigoRepetido(Builder $query, string $codigo, Model $registro, string $mensaje): void
    {
        $query->whereRaw('LOWER(TRIM(codigo)) = LOWER(?)', [trim($codigo)]);
        if ($registro->exists) {
            $query->whereKeyNot($registro->getKey());
        }
        if ($query->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['codigo' => $mensaje]);
        }
    }

    /** @param array{descripcion?: string|null} $datos */
    private function descripcion(array $datos): ?string
    {
        $descripcion = isset($datos['descripcion']) ? trim($datos['descripcion']) : null;

        return $descripcion === '' ? null : $descripcion;
    }

    private function persistir(Model $registro, string $mensaje): void
    {
        if (! $registro->save()) {
            throw ValidationException::withMessages(['guardar' => $mensaje]);
        }
    }

    private function eliminar(Model $registro, string $mensaje): void
    {
        if (! $registro->delete()) {
            throw ValidationException::withMessages(['eliminar' => $mensaje]);
        }
    }
}
