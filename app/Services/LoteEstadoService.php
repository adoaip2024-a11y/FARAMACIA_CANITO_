<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Bloqueo y desbloqueo manual de lotes. Solo cambia `lote.estado` entre ACTIVO y BLOQUEADO:
 * las existencias, la cantidad inicial y los movimientos no se tocan. Ventas y salidas FIFO
 * ya usan únicamente lotes ACTIVO, así que un lote bloqueado deja de venderse de inmediato.
 */
class LoteEstadoService
{
    /** Bloquea un lote ACTIVO, por ejemplo ante un retiro sanitario, daño o duda sobre el producto. */
    public function bloquear(int|string $producto, int|string $lote, User $actor): Lote
    {
        return $this->cambiar($producto, $lote, $actor, 'ACTIVO', 'BLOQUEADO');
    }

    /** Devuelve a la venta un lote BLOQUEADO que no esté vencido y tenga fecha si el producto la exige. */
    public function desbloquear(int|string $producto, int|string $lote, User $actor): Lote
    {
        return $this->cambiar($producto, $lote, $actor, 'BLOQUEADO', 'ACTIVO');
    }

    /** Motivo por el que un lote BLOQUEADO no puede volver a ACTIVO, o null si puede. */
    public function impedimentoParaDesbloquear(Lote $lote): ?string
    {
        $hoy = CarbonImmutable::now('America/La_Paz')->toDateString();
        if ($lote->fecha_vencimiento !== null && $lote->fecha_vencimiento->toDateString() < $hoy) {
            return 'El lote está vencido y no puede volver a la venta. Retira sus existencias con un ajuste de salida.';
        }
        if ($lote->producto->requiere_vencimiento && $lote->fecha_vencimiento === null) {
            return 'El producto exige fecha de vencimiento y este lote no la tiene, así que no puede volver a la venta.';
        }

        return null;
    }

    private function cambiar(int|string $producto, int|string $id, User $actor, string $desde, string $hacia): Lote
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        $db = (new Lote)->getConnection();
        $lote = $db->transaction(function () use ($producto, $id, $desde, $hacia, $db): Lote {
            $lote = Lote::query()->with('producto')->where('id_producto', $producto)->whereKey($id)->lockForUpdate()->first();
            if ($lote === null) {
                throw (new ModelNotFoundException)->setModel(Lote::class, [$id]);
            }
            if ($lote->estado !== $desde) {
                throw ValidationException::withMessages(['estado' => match (true) {
                    $lote->estado === $hacia => $hacia === 'BLOQUEADO' ? 'El lote ya está bloqueado.' : 'El lote ya está activo.',
                    $hacia === 'BLOQUEADO' => 'Solo se puede bloquear un lote ACTIVO. Este lote está '.$lote->estado.'.',
                    default => 'Solo se puede desbloquear un lote BLOQUEADO. Este lote está '.$lote->estado.'.',
                }]);
            }
            if ($hacia === 'ACTIVO' && ($impedimento = $this->impedimentoParaDesbloquear($lote)) !== null) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }
            if ($db->table('lote')->where('id_lote', $lote->getKey())->where('estado', $desde)->update(['estado' => $hacia]) !== 1) {
                throw ValidationException::withMessages(['estado' => 'El lote cambió mientras se procesaba. Revisa su estado e inténtalo de nuevo.']);
            }

            return $lote->refresh();
        });
        Log::info('Estado de lote cambiado manualmente.', ['id_lote' => (string) $lote->getKey(), 'id_producto' => (string) $lote->id_producto,
            'desde' => $desde, 'hacia' => $hacia, 'id_usuario' => (string) $actor->getKey()]);

        return $lote;
    }
}
