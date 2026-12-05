<?php

namespace App\Services;

use App\Models\Cliente;
use App\Support\BusquedaLiteral;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class ClienteVentaService
{
    public const NO_REGISTRADO = 'Cliente no registrado';

    public function __construct(private readonly VentaPagoService $pagos) {}

    public function buscar(string $buscar): array
    {
        $query = Cliente::query()->whereRaw('LOWER(TRIM(nombre)) <> ?', [Str::lower(self::NO_REGISTRADO)]);
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static fn (Builder $q): Builder => $q->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])
                ->orWhereRaw("apellido LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("ci LIKE ? ESCAPE '!'", [$patron]));
        }

        return $query->orderBy('nombre')->orderBy('id_cliente')->limit(30)->get(['id_cliente', 'nombre', 'apellido', 'ci'])
            ->map(static fn (Cliente $c): array => ['id' => (string) $c->getKey(), 'nombre' => trim($c->nombre.' '.$c->apellido), 'ci' => $c->ci])->all();
    }

    public function resolver(int|string|null $id): Cliente
    {
        if ((new Cliente)->getConnection()->transactionLevel() === 0) {
            throw new LogicException('El cliente se resuelve dentro de la transacción de venta.');
        }
        $this->pagos->catalogo(true);
        if ($id !== null) {
            $cliente = Cliente::query()->lockForUpdate()->find($id);
            if ($cliente === null) {
                throw ValidationException::withMessages(['id_cliente' => 'El cliente seleccionado no existe.']);
            }

            return $cliente;
        }
        $coincidencias = Cliente::query()->whereRaw('LOWER(TRIM(nombre)) = ?', [Str::lower(self::NO_REGISTRADO)])->lockForUpdate()->get();
        if ($coincidencias->count() > 1 || ($coincidencias->count() === 1 && ! $this->esNoRegistrado($coincidencias->first()))) {
            throw ValidationException::withMessages(['id_cliente' => 'El registro reservado Cliente no registrado es ambiguo. No se modifica ni se duplica.']);
        }
        if ($coincidencias->count() === 1) {
            return $coincidencias->first();
        }
        $cliente = new Cliente;
        $cliente->fill(['nombre' => self::NO_REGISTRADO, 'apellido' => null, 'ci' => null, 'telefono' => null, 'direccion' => null]);
        if (! $cliente->save()) {
            throw ValidationException::withMessages(['id_cliente' => 'No se pudo registrar el cliente genérico.']);
        }

        return $cliente;
    }

    public function esNoRegistrado(Cliente $cliente): bool
    {
        return Str::lower(trim($cliente->nombre)) === Str::lower(self::NO_REGISTRADO) && $cliente->apellido === null
            && $cliente->ci === null && $cliente->telefono === null && $cliente->direccion === null;
    }
}
