<?php

namespace App\Services;

use App\Models\TipoPago;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Administra los métodos de pago. Las ventas reconocen Efectivo y QR por su nombre (VentaPagoService::MEDIOS),
 * por eso aquí no se renombran: se crean los que faltan, se activan o desactivan y se eliminan los sobrantes sin pagos.
 * Cada operación bloquea todo el catálogo, igual que la confirmación de una venta, para no cruzarse con ella.
 */
class TipoPagoAdministracionService
{
    public const ETIQUETAS = ['EFECTIVO' => 'Efectivo', 'QR' => 'QR'];

    public function __construct(private readonly VentaPagoService $ventas) {}

    /**
     * @return array{metodos: Collection<int, TipoPago>, codigos: array<string, ?string>, faltantes: list<string>, duplicados: list<string>, activos: list<string>, listo: bool}
     */
    public function resumen(): array
    {
        $metodos = TipoPago::query()->withCount('pagos')->orderBy('id_tipo_pago')->get();
        $codigos = [];
        $porCodigo = [];
        foreach ($metodos as $metodo) {
            $codigo = $this->ventas->codigo($metodo);
            $codigos[(string) $metodo->getKey()] = $codigo;
            if ($codigo !== null) {
                $porCodigo[$codigo][] = $metodo;
            }
        }
        $faltantes = array_values(array_diff(VentaPagoService::MEDIOS, array_keys($porCodigo)));
        $duplicados = [];
        $activos = [];
        foreach (VentaPagoService::MEDIOS as $codigo) {
            $registros = $porCodigo[$codigo] ?? [];
            if (count($registros) > 1) {
                $duplicados[] = $codigo;
            } elseif (count($registros) === 1 && $registros[0]->estado === TipoPago::ACTIVE_STATUS) {
                $activos[] = $codigo;
            }
        }

        return ['metodos' => $metodos, 'codigos' => $codigos, 'faltantes' => $faltantes, 'duplicados' => $duplicados,
            'activos' => $activos, 'listo' => $faltantes === [] && $duplicados === [] && $activos !== []];
    }

    public function crear(string $codigo, User $actor): TipoPago
    {
        $this->autorizar($actor);
        if (! isset(self::ETIQUETAS[$codigo])) {
            throw ValidationException::withMessages(['medio' => 'Solo se pueden crear Efectivo y QR, los medios que acepta la venta.']);
        }

        return $this->conCatalogo(function (Collection $tipos) use ($codigo): TipoPago {
            if ($tipos->contains(fn (TipoPago $tipo): bool => $this->ventas->codigo($tipo) === $codigo)) {
                throw ValidationException::withMessages(['medio' => self::ETIQUETAS[$codigo].' ya está configurado.']);
            }
            $tipo = new TipoPago;
            $tipo->nombre = $codigo;
            $tipo->estado = TipoPago::ACTIVE_STATUS;
            if (! $tipo->save()) {
                throw ValidationException::withMessages(['medio' => 'No se pudo crear el método de pago.']);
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
            $codigo = $this->ventas->codigo($tipo);
            if ($codigo !== null && $tipos->filter(fn (TipoPago $otro): bool => $this->ventas->codigo($otro) === $codigo)->count() === 1) {
                throw ValidationException::withMessages(['eliminar' => self::ETIQUETAS[$codigo].' es necesario para cobrar las ventas. Puedes desactivarlo, pero no eliminarlo.']);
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
