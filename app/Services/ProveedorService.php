<?php

namespace App\Services;

use App\Models\Proveedor;
use App\Models\User;
use App\Support\BusquedaLiteral;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class ProveedorService
{
    public function listar(string $buscar = '', int $pagina = 1): LengthAwarePaginator
    {
        $query = Proveedor::query()->withCount('compras')->orderBy('nombre')->orderBy('id_proveedor');
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static function (Builder $q) use ($patron): void {
                $q->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("razon_social LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("nit LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        return $query->paginate(25, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $id): Proveedor
    {
        return Proveedor::query()->withCount('compras')->findOrFail($id);
    }

    /** @param array<string, mixed> $datos */
    public function guardar(array $datos, User $actor, int|string|null $id = null): Proveedor
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        try {
            return (new Proveedor)->getConnection()->transaction(function () use ($datos, $id): Proveedor {
                $proveedor = $id === null ? new Proveedor : Proveedor::query()->lockForUpdate()->findOrFail($id);
                foreach (['nombre', 'razon_social', 'nit', 'telefono', 'correo', 'direccion'] as $campo) {
                    $valor = isset($datos[$campo]) ? trim($datos[$campo]) : null;
                    $proveedor->{$campo} = $valor === '' ? null : $valor;
                }
                if (! $proveedor->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo guardar el proveedor.']);
                }

                return $proveedor;
            });
        } catch (UniqueConstraintViolationException $error) {
            if ($error->index === 'uq_prov_nit') {
                throw ValidationException::withMessages(['nit' => 'Este NIT ya está registrado.']);
            }
            throw $error;
        }
    }
}
