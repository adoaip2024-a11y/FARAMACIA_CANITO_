<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\ValidationException;

class ProductoHistorialService
{
    public const CAMPOS_IDENTIDAD = ['concentracion', 'contenido', 'id_forma_farmaceutica', 'id_medida', 'requiere_vencimiento'];

    public function tieneHistorial(Producto $producto): bool
    {
        if ($producto->lotes()->exists()) {
            return true;
        }

        $connection = $producto->getConnection();
        $unidades = UnidadComercial::on($producto->getConnectionName())
            ->where('id_producto', $producto->getKey())->select('id_unidad_comercial');
        foreach (['detalle_compra', 'detalle_venta', 'detalle_ingreso', 'detalle_egreso'] as $table) {
            if ($connection->table($table)->whereIn('id_unidad_comercial', clone $unidades)->exists()) {
                return true;
            }
        }

        return $producto->existenciasPresentacion()->where(static function (Builder $existencias): void {
            $existencias->where('cantidad', '>', 0)->orWhereExists(static function (QueryBuilder $movimientos): void {
                $movimientos->selectRaw('1')->from('detalle_movimiento_presentacion')
                    ->whereColumn('detalle_movimiento_presentacion.id_existencia_presentacion', 'existencia_presentacion.id_existencia_presentacion');
            });
        })->exists();
    }

    /** @param array<string, mixed> $datos */
    public function validarIdentidad(Producto $producto, array $datos, bool $conHistorial): void
    {
        if (! $conHistorial) {
            return;
        }
        $errors = [];
        foreach (self::CAMPOS_IDENTIDAD as $field) {
            if (! array_key_exists($field, $datos)) {
                continue;
            }
            $actual = $field === 'requiere_vencimiento' ? (string) (int) $producto->getAttribute($field) : (string) $producto->getAttribute($field);
            $propuesto = $field === 'requiere_vencimiento' ? (string) (int) (bool) $datos[$field] : (string) $datos[$field];
            if ($actual !== $propuesto) {
                $errors[$field] = 'Este atributo está protegido porque el producto tiene lotes o historial operativo.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
