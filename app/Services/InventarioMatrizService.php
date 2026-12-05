<?php

namespace App\Services;

use App\Models\ExistenciaPresentacion;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use LogicException;

class InventarioMatrizService
{
    public function __construct(private readonly ConversionPresentacionService $conversiones) {}

    /** @param iterable<ExistenciaPresentacion> $existencias
     * @param  iterable<UnidadComercial>  $unidades
     */
    public function saldoFisico(iterable $existencias, iterable $unidades): string
    {
        $porId = [];
        foreach ($unidades as $unidad) {
            $porId[(string) $unidad->getKey()] = $unidad;
        }
        $total = '0';
        foreach ($existencias as $existencia) {
            $unidad = $porId[(string) $existencia->id_unidad_comercial] ?? null;
            if ($unidad === null || (string) $unidad->id_producto !== (string) $existencia->id_producto) {
                throw ValidationException::withMessages(['inventario' => 'La existencia y su presentación no corresponden al mismo producto.']);
            }
            $total = $this->conversiones->sumar($total, $this->conversiones->cantidadBase($existencia->cantidad, $unidad->factor_conversion_base));
        }

        return $total;
    }

    public function asegurar(Producto $producto): int
    {
        $connection = $producto->getConnection();
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('La matriz requiere una transacción y bloqueo del producto.');
        }
        $producto = Producto::on($connection->getName())->lockForUpdate()->findOrFail($producto->getKey());
        $unidades = $producto->unidadesComerciales()->orderBy('id_unidad_comercial')->lockForUpdate()->get();
        $this->conversiones->validarCadena($producto, $unidades);
        $lotes = $producto->lotes()->orderBy('id_lote')->lockForUpdate()->get();
        $existencias = $producto->existenciasPresentacion()->orderBy('id_lote')->orderBy('id_unidad_comercial')->lockForUpdate()->get();
        $creadas = 0;
        foreach ($lotes as $lote) {
            $filas = $existencias->where('id_lote', $lote->getKey());
            if ($this->saldoFisico($filas, $unidades) !== (string) $lote->cantidad_disponible) {
                throw ValidationException::withMessages(['inventario' => 'El lote '.$lote->getKey().' presenta un descuadre previo. No se reparan ni modifican sus saldos.']);
            }
            foreach ($unidades as $unidad) {
                if ($filas->contains('id_unidad_comercial', $unidad->getKey())) {
                    continue;
                }
                $existencia = new ExistenciaPresentacion;
                $existencia->setConnection($connection->getName());
                $existencia->id_producto = $producto->getKey();
                $existencia->id_lote = $lote->getKey();
                $existencia->id_unidad_comercial = $unidad->getKey();
                $existencia->cantidad = '0';
                if (! $existencia->save()) {
                    throw ValidationException::withMessages(['inventario' => 'No se pudo completar la matriz de existencias.']);
                }
                $creadas++;
            }
        }

        return $creadas;
    }

    public function inicializar(int|string $idProducto, User $usuario): int
    {
        if (! $usuario->isActive() || ! $usuario->isAdministrator()) {
            throw new AuthorizationException;
        }
        $connection = (new Producto)->getConnection();

        return $connection->transaction(fn (): int => $this->asegurar(Producto::on($connection->getName())->lockForUpdate()->findOrFail($idProducto)));
    }

    public function verificarCompleta(Producto $producto, bool $bloquear = false): void
    {
        if ($bloquear && $producto->getConnection()->transactionLevel() === 0) {
            throw new LogicException('La verificación bloqueada requiere una transacción.');
        }
        if ($bloquear) {
            $unidades = $producto->unidadesComerciales()->orderBy('id_unidad_comercial')->lockForUpdate()->get();
            $lotes = $producto->lotes()->orderBy('id_lote')->lockForUpdate()->get();
            $filas = $producto->existenciasPresentacion()->orderBy('id_lote')->orderBy('id_unidad_comercial')->lockForUpdate()->get();
        } else {
            $unidades = $producto->unidadesComerciales;
            $lotes = $producto->lotes;
            $filas = $lotes->flatMap(static fn (Lote $lote) => $lote->existenciasPresentacion);
        }
        $this->conversiones->validarCadena($producto, $unidades);
        $ids = $unidades->modelKeys();
        $ids = array_map('strval', $ids);
        sort($ids, SORT_STRING);
        foreach ($lotes as $lote) {
            $existencias = $filas->where('id_lote', $lote->getKey());
            $actuales = $existencias->pluck('id_unidad_comercial')->map(static fn (mixed $id): string => (string) $id)->all();
            sort($actuales, SORT_STRING);
            if ($actuales !== $ids || $this->saldoFisico($existencias, $unidades) !== (string) $lote->cantidad_disponible) {
                throw ValidationException::withMessages(['inventario' => 'La matriz de existencias está incompleta o descuadrada. No se inicializa ni repara durante una venta.']);
            }
        }
        $producto->setRelation('unidadesComerciales', $unidades);
    }
}
