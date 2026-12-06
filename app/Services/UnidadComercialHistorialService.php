<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

class UnidadComercialHistorialService
{
    /** @return array{utilizada: bool, existencias_positivas: bool} */
    public function resumen(UnidadComercial $unidad): array
    {
        if ($unidad->getKey() === null) {
            return ['utilizada' => false, 'existencias_positivas' => false];
        }
        $positivas = $unidad->existenciasPresentacion()->where('cantidad', '>', 0)->exists();
        $utilizada = $positivas;
        foreach (['detalle_compra', 'detalle_venta', 'detalle_ingreso', 'detalle_egreso'] as $tabla) {
            $utilizada = $unidad->getConnection()->table($tabla)
                ->where('id_unidad_comercial', $unidad->getKey())->exists() || $utilizada;
        }
        $movimientos = $unidad->existenciasPresentacion()->whereExists(static function (Builder $query): void {
            $query->selectRaw('1')->from('detalle_movimiento_presentacion')
                ->whereColumn('detalle_movimiento_presentacion.id_existencia_presentacion', 'existencia_presentacion.id_existencia_presentacion');
        })->exists();

        return ['utilizada' => $utilizada || $movimientos, 'existencias_positivas' => $positivas];
    }

    /** @param iterable<UnidadComercial> $unidades */
    public function estructuraProtegida(UnidadComercial $unidad, iterable $unidades): bool
    {
        foreach ($this->contenedorasIncluidaActual($unidad, $unidades) as $relacionada) {
            $historial = $this->resumen($relacionada);
            if ($historial['utilizada'] || $historial['existencias_positivas']) {
                return true;
            }
        }

        return false;
    }

    /** @param iterable<UnidadComercial> $unidades Instantánea bajo bloqueo del producto al guardar. */
    public function validarCambios(Producto $producto, UnidadComercial $actual, UnidadComercial $propuesta, iterable $unidades): void
    {
        if ((string) $actual->getKey() !== (string) $propuesta->getKey()
            || (string) $actual->id_producto !== (string) $propuesta->id_producto
            || (string) $propuesta->id_producto !== (string) $producto->getKey()
            || $actual->es_unidad_base !== $propuesta->es_unidad_base) {
            throw ValidationException::withMessages(['conversion' => 'No se permite cambiar el producto propietario ni la identidad de la unidad base.']);
        }
        $estructuraCambiada = (string) $actual->factor_conversion_base !== (string) $propuesta->factor_conversion_base
            || (string) $actual->id_unidad_fraccionamiento !== (string) $propuesta->id_unidad_fraccionamiento;
        if ($estructuraCambiada && ($actual->es_unidad_base || $this->estructuraProtegida($actual, $unidades))) {
            throw ValidationException::withMessages(['factor_conversion_base' => 'El factor y el destino están protegidos por la unidad base, existencias o historial de esta presentación y sus contenedoras.']);
        }
        if (($actual->estado !== UnidadComercial::ACTIVE_STATUS && $propuesta->estado === UnidadComercial::ACTIVE_STATUS)
            || (! $actual->habilitada_compra && $propuesta->habilitada_compra)
            || (! $actual->habilitada_venta && $propuesta->habilitada_venta)) {
            $base = null;
            foreach ($unidades as $unidad) {
                if ($unidad->es_unidad_base) {
                    $base = $unidad;
                    break;
                }
            }
            if ($producto->estado !== Producto::ACTIVE_STATUS) {
                throw ValidationException::withMessages(['estado' => 'Para activar o habilitar una presentación, primero activa el producto.']);
            }
            $regla = $base === null ? null : app(PoliticaPresentacionService::class)->clasificacion($producto, $propuesta, $base);
            if ($regla === null
                || ($propuesta->habilitada_compra && ! in_array('compra', $regla['operaciones'], true))
                || ($propuesta->habilitada_venta && ! in_array('venta', $regla['operaciones'], true))) {
                throw ValidationException::withMessages(['tipo_envase_primario' => 'Para activar o habilitar, elige el tipo de envase primario: así el sistema aprueba la presentación al guardar.']);
            }
            app(InventarioMatrizService::class)->verificarCompleta($producto, true);
        }
        if ($actual->estado !== $propuesta->estado && $propuesta->estado === UnidadComercial::INACTIVE_STATUS) {
            if ($actual->es_unidad_base && $producto->estado === Producto::ACTIVE_STATUS) {
                throw ValidationException::withMessages(['estado' => 'No se puede desactivar la unidad base de un producto activo.']);
            }
            if ($this->resumen($actual)['existencias_positivas']) {
                throw ValidationException::withMessages(['estado' => 'No se puede desactivar una presentación con existencias positivas.']);
            }
        }
    }

    /** @param iterable<UnidadComercial> $unidades
     * @return list<UnidadComercial>
     */
    private function contenedorasIncluidaActual(UnidadComercial $unidad, iterable $unidades): array
    {
        $pendientes = [(string) $unidad->getKey() => $unidad];
        $todas = is_array($unidades) ? $unidades : iterator_to_array($unidades);
        do {
            $cantidad = count($pendientes);
            foreach ($todas as $candidata) {
                if ($candidata->id_unidad_fraccionamiento !== null
                    && isset($pendientes[(string) $candidata->id_unidad_fraccionamiento])) {
                    $pendientes[(string) $candidata->getKey()] = $candidata;
                }
            }
        } while (count($pendientes) !== $cantidad);

        return array_values($pendientes);
    }
}
