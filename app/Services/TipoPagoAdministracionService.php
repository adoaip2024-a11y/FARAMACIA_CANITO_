<?php

namespace App\Services;

use App\Models\TipoPago;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Administra los métodos de pago que ofrece Nueva venta. La venta reconoce cada método por su nombre normalizado
 * (VentaPagoService::codigo), por eso aquí no se renombran: se agregan, se activan o desactivan y se eliminan
 * los que no tienen pagos. Cada operación bloquea todo el catálogo, igual que la confirmación de una venta.
 */
class TipoPagoAdministracionService
{
    /**
     * @return array{metodos: Collection<int, TipoPago>, codigos: array<string, ?string>, etiquetas: array<string, string>, duplicados: list<string>, codigosDuplicados: list<string>, activos: list<string>, listo: bool}
     */
    public function resumen(): array
    {
        $metodos = TipoPago::query()->withCount('pagos')->orderBy('id_tipo_pago')->get();
        $codigos = [];
        $etiquetas = [];
        $porCodigo = [];
        foreach ($metodos as $metodo) {
            $codigo = VentaPagoService::codigo($metodo);
            $codigos[(string) $metodo->getKey()] = $codigo;
            $etiquetas[(string) $metodo->getKey()] = VentaPagoService::etiqueta($metodo);
            if ($codigo !== null) {
                $porCodigo[$codigo][] = $metodo;
            }
        }
        $duplicados = [];
        $codigosDuplicados = [];
        $activos = [];
        foreach ($porCodigo as $codigo => $registros) {
            if (count($registros) > 1) {
                $duplicados[] = VentaPagoService::etiqueta($registros[0]);
                $codigosDuplicados[] = (string) $codigo;
            } elseif ($registros[0]->estado === TipoPago::ACTIVE_STATUS) {
                $activos[] = VentaPagoService::etiqueta($registros[0]);
            }
        }

        return ['metodos' => $metodos, 'codigos' => $codigos, 'etiquetas' => $etiquetas, 'duplicados' => $duplicados,
            'codigosDuplicados' => $codigosDuplicados, 'activos' => $activos, 'listo' => $duplicados === [] && $activos !== []];
    }

    public function crear(string $nombre, User $actor): TipoPago
    {
        $this->autorizar($actor);
        $nombre = Str::squish($nombre);
        $codigo = VentaPagoService::normalizarCodigo($nombre);
        if ($codigo === null || mb_strlen($nombre) > 255) {
            throw ValidationException::withMessages(['nombre' => 'Escribe el nombre del método, con hasta 255 caracteres.']);
        }

        return $this->conCatalogo(function (Collection $tipos) use ($nombre, $codigo): TipoPago {
            $existente = $tipos->first(fn (TipoPago $tipo): bool => VentaPagoService::codigo($tipo) === $codigo);
            if ($existente !== null) {
                throw ValidationException::withMessages(['nombre' => 'Ya existe el método '.VentaPagoService::etiqueta($existente).'. Puedes activarlo o desactivarlo en la lista.']);
            }
            $tipo = new TipoPago;
            $tipo->nombre = $nombre;
            $tipo->estado = TipoPago::ACTIVE_STATUS;
            if (! $tipo->save()) {
                throw ValidationException::withMessages(['nombre' => 'No se pudo agregar el método de pago.']);
            }

            return $tipo;
        });
    }

    public function cambiarEstado(int|string $id, string $estado, User $actor): TipoPago
    {
        $this->autorizar($actor);
        if (! in_array($estado, [TipoPago::ACTIVE_STATUS, TipoPago::INACTIVE_STATUS], true)) {
            throw ValidationException::withMessages(['estado' => 'Elige Activo o Inactivo.']);
        }

        return $this->conCatalogo(function (Collection $tipos) use ($id, $estado): TipoPago {
            $tipo = $this->buscar($tipos, $id);
            $tipo->estado = $estado;
            if (! $tipo->save()) {
                throw ValidationException::withMessages(['estado' => 'No se pudo cambiar el estado del método de pago.']);
            }

            return $tipo;
        });
    }

    public function eliminar(int|string $id, User $actor): void
    {
        $this->autorizar($actor);
        $this->conCatalogo(function (Collection $tipos) use ($id): void {
            $tipo = $this->buscar($tipos, $id);
            if ($tipo->pagos()->exists()) {
                throw ValidationException::withMessages(['eliminar' => 'Este método tiene pagos registrados. Puedes desactivarlo, pero no eliminarlo.']);
            }
            if (! $tipo->delete()) {
                throw ValidationException::withMessages(['eliminar' => 'No se pudo eliminar el método de pago.']);
            }
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Collection<int, TipoPago>): T  $operacion
     * @return T
     */
    private function conCatalogo(Closure $operacion): mixed
    {
        return (new TipoPago)->getConnection()->transaction(
            static fn (): mixed => $operacion(TipoPago::query()->orderBy('id_tipo_pago')->lockForUpdate()->get())
        );
    }

    /** @param Collection<int, TipoPago> $tipos */
    private function buscar(Collection $tipos, int|string $id): TipoPago
    {
        $tipo = $tipos->first(static fn (TipoPago $tipo): bool => (string) $tipo->getKey() === (string) $id);
        if ($tipo === null) {
            throw (new ModelNotFoundException)->setModel(TipoPago::class, [$id]);
        }

        return $tipo;
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
    }
}
