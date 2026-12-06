<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\User;
use App\Models\Venta;
use App\Support\BusquedaLiteral;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Administra los clientes registrados. El registro reservado «Cliente no registrado» lo resuelve
 * ClienteVentaService durante la venta: aquí no se crea, no se modifica y no se elimina.
 */
class ClienteAdministracionService
{
    private const CAMPOS = ['nombre', 'apellido', 'ci', 'telefono', 'direccion'];

    /** @return LengthAwarePaginator<int, Cliente> */
    public function listar(string $buscar = '', int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        $query = Cliente::query()->withCount('ventas')->orderBy('nombre')->orderBy('apellido')->orderBy('id_cliente');
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static function (Builder $nested) use ($patron): void {
                $nested->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("apellido LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("ci LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("telefono LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        return $query->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $id): Cliente
    {
        return Cliente::query()->withCount('ventas')->findOrFail($id);
    }

    /** @return Collection<int, Venta> */
    public function ultimasVentas(Cliente $cliente, int $cantidad = 5): Collection
    {
        return $cliente->ventas()->orderByDesc('fecha')->orderByDesc('hora')->orderByDesc('id_venta')->limit($cantidad)
            ->get(['id_venta', 'nro_comprobante', 'fecha', 'hora', 'monto_total', 'estado', 'id_cliente']);
    }

    /** @param array{nombre: string, apellido?: string|null, ci?: string|null, telefono?: string|null, direccion?: string|null} $datos */
    public function guardar(array $datos, User $actor, int|string|null $id = null): Cliente
    {
        $this->autorizar($actor);
        if (Str::lower(trim($datos['nombre'])) === Str::lower(ClienteVentaService::NO_REGISTRADO)) {
            throw ValidationException::withMessages(['nombre' => 'Este nombre está reservado para las ventas sin cliente registrado.']);
        }

        try {
            return (new Cliente)->getConnection()->transaction(function () use ($datos, $id): Cliente {
                $cliente = $id === null ? new Cliente : Cliente::query()->lockForUpdate()->findOrFail($id);
                if ($cliente->exists && $cliente->esReservado()) {
                    throw ValidationException::withMessages(['guardar' => 'El registro reservado «'.ClienteVentaService::NO_REGISTRADO.'» lo administra Ventas y no se modifica.']);
                }
                foreach (self::CAMPOS as $campo) {
                    $valor = isset($datos[$campo]) ? trim($datos[$campo]) : null;
                    $cliente->{$campo} = $valor === '' ? null : $valor;
                }
                if ($cliente->ci !== null) {
                    $repetido = Cliente::query()->whereRaw('LOWER(TRIM(ci)) = LOWER(?)', [$cliente->ci]);
                    if ($cliente->exists) {
                        $repetido->whereKeyNot($cliente->getKey());
                    }
                    if ($repetido->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages(['ci' => 'Ya existe un cliente con este CI.']);
                    }
                }
                if (! $cliente->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo guardar el cliente.']);
                }

                return $cliente;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['ci' => 'Ya existe un cliente con este CI.']);
        }
    }

    public function eliminar(int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        (new Cliente)->getConnection()->transaction(function () use ($id): void {
            $cliente = Cliente::query()->lockForUpdate()->findOrFail($id);
            if ($cliente->esReservado()) {
                throw ValidationException::withMessages(['eliminar' => 'El registro reservado «'.ClienteVentaService::NO_REGISTRADO.'» lo administra Ventas y no se elimina.']);
            }
            if ($cliente->ventas()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Este cliente tiene ventas registradas. Se conserva para mantener el historial.']);
            }
            if (! $cliente->delete()) {
                throw ValidationException::withMessages(['eliminar' => 'No se pudo eliminar el cliente.']);
            }
        });
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
    }
}
