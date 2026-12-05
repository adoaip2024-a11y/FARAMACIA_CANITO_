<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Validation\ValidationException;

class PoliticaPresentacionService
{
    public function __construct(private readonly Repository $config) {}

    /** @return array{version: string, tipo_envase_primario: string, operaciones: list<string>, permite_fraccionamiento: bool}|null */
    public function clasificacion(Producto $producto, UnidadComercial $unidad, UnidadComercial $base): ?array
    {
        if ((string) $unidad->id_producto !== (string) $producto->getKey()
            || (string) $base->id_producto !== (string) $producto->getKey()
            || ! $base->es_unidad_base || (string) $base->factor_conversion_base !== '1'
            || $base->id_unidad_fraccionamiento !== null || $unidad->getKey() === null) {
            return null;
        }
        $version = $this->config->get('presentaciones.version');
        if (! is_string($version) || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1) {
            return null;
        }
        $connection = $producto->getConnection();
        $entornos = $this->config->get('presentaciones.entornos', []);
        if (! is_array($entornos)) {
            return null;
        }
        $coincidencias = array_values(array_filter($entornos, static fn (mixed $entorno): bool => is_array($entorno)
            && is_string($entorno['host'] ?? null) && is_int($entorno['port'] ?? null)
            && is_string($entorno['database'] ?? null) && is_int($entorno['server_id'] ?? null)
            && ($entorno['host'] ?? null) === $connection->getConfig('host')
            && (string) ($entorno['port'] ?? '') === (string) $connection->getConfig('port')
            && ($entorno['database'] ?? null) === $connection->getDatabaseName()));
        if (count($coincidencias) !== 1) {
            return null;
        }
        $entorno = $coincidencias[0];
        $identidad = $connection->selectOne('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor');
        if ($identidad === null || $identidad->base !== $entorno['database']
            || (string) $identidad->puerto !== (string) $entorno['port']
            || (string) $identidad->servidor !== (string) ($entorno['server_id'] ?? '')) {
            throw ValidationException::withMessages(['politica' => 'La identidad real no coincide con el entorno aprobado de la política.']);
        }
        $reglaProducto = $entorno['productos'][$producto->getKey()] ?? null;
        if (! is_array($reglaProducto) || ! is_array($reglaProducto['presentaciones'] ?? null)
            || (! is_int($reglaProducto['id_forma_farmaceutica'] ?? null) && ! is_string($reglaProducto['id_forma_farmaceutica'] ?? null))
            || (! is_int($reglaProducto['id_unidad_base'] ?? null) && ! is_string($reglaProducto['id_unidad_base'] ?? null))
            || (string) ($reglaProducto['id_forma_farmaceutica'] ?? '') !== (string) $producto->id_forma_farmaceutica
            || (string) ($reglaProducto['id_unidad_base'] ?? '') !== (string) $base->getKey()
            || ! in_array($reglaProducto['tipo_envase_primario'] ?? null, ['tableta', 'capsula', 'ampolla', 'vial', 'frasco', 'tubo', 'envase'], true)) {
            return null;
        }
        $regla = $reglaProducto['presentaciones'][$unidad->getKey()] ?? null;
        if (! is_array($regla) || ! is_array($regla['operaciones'] ?? null)
            || array_filter($regla['operaciones'], static fn (mixed $operacion): bool => ! is_string($operacion)) !== []
            || ! array_is_list($regla['operaciones']) || array_diff($regla['operaciones'], ['compra', 'venta']) !== []
            || count(array_unique($regla['operaciones'])) !== count($regla['operaciones'])
            || ! is_bool($regla['permite_fraccionamiento'] ?? null)
            || ! array_key_exists('id_unidad_fraccionamiento', $regla)
            || (! is_int($regla['factor_conversion_base'] ?? null) && ! is_string($regla['factor_conversion_base'] ?? null))
            || ($regla['id_unidad_fraccionamiento'] !== null && ! is_int($regla['id_unidad_fraccionamiento']) && ! is_string($regla['id_unidad_fraccionamiento']))
            || (string) ($regla['factor_conversion_base'] ?? '') !== (string) $unidad->factor_conversion_base
            || ($regla['id_unidad_fraccionamiento'] === null) !== ($unidad->id_unidad_fraccionamiento === null)
            || (string) $regla['id_unidad_fraccionamiento'] !== (string) $unidad->id_unidad_fraccionamiento
            || $regla['permite_fraccionamiento'] !== ($unidad->id_unidad_fraccionamiento !== null)) {
            return null;
        }

        return [
            'version' => $version,
            'tipo_envase_primario' => $reglaProducto['tipo_envase_primario'],
            'operaciones' => $regla['operaciones'],
            'permite_fraccionamiento' => $regla['permite_fraccionamiento'],
        ];
    }
}
