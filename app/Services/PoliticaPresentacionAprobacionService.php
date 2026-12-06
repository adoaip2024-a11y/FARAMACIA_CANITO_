<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Arma las aprobaciones de presentaciones para esta instalación. Solo consulta la base de datos: nunca la modifica.
 */
class PoliticaPresentacionAprobacionService
{
    /** Tipos de envase primario que admite la política. */
    public const ENVASES = ['tableta', 'capsula', 'ampolla', 'vial', 'frasco', 'tubo', 'envase'];

    /** Nombres para mostrar de cada tipo de envase. */
    public const NOMBRES_ENVASE = [
        'tableta' => 'Tableta', 'capsula' => 'Cápsula', 'ampolla' => 'Ampolla', 'vial' => 'Vial',
        'frasco' => 'Frasco', 'tubo' => 'Tubo', 'envase' => 'Otro envase (sobre, bolsa, caja…)',
    ];

    public function __construct(
        private readonly PoliticaPresentacionService $politica,
        private readonly PoliticaPresentacionAlmacenService $almacen,
    ) {}

    /**
     * Identidad real del servidor al que está conectada la aplicación.
     *
     * @return array{host: string, port: int, database: string, server_id: int}
     */
    public function identidad(): array
    {
        $conexion = (new Producto)->getConnection();
        $host = $conexion->getConfig('host');
        $fila = $conexion->selectOne('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor');
        if (! is_string($host) || $host === '' || $fila === null || ! is_string($fila->base)
            || $fila->base !== $conexion->getDatabaseName()
            || (string) $fila->puerto !== (string) $conexion->getConfig('port')
            || ! is_numeric($fila->servidor)) {
            throw new RuntimeException('La conexión configurada no coincide con el servidor que responde. Revisa el perfil de la aplicación antes de aprobar presentaciones.');
        }

        return ['host' => $host, 'port' => (int) $fila->puerto, 'database' => $fila->base, 'server_id' => (int) $fila->servidor];
    }

    /**
     * Reglas de productos aprobadas para esta instalación.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{host: string, port: int, database: string, server_id: int}  $identidad
     * @return array<int|string, array<string, mixed>>
     */
    public function productosAprobados(array $politica, array $identidad): array
    {
        $coincidencias = array_values(array_filter($politica['entornos'], fn (mixed $entorno): bool => $this->coincide($entorno, $identidad)));
        if (count($coincidencias) > 1) {
            throw new RuntimeException('Las aprobaciones tienen más de un bloque para esta instalación. Deja solo uno antes de continuar.');
        }
        $productos = $coincidencias[0]['productos'] ?? [];

        return is_array($productos) ? $productos : [];
    }

    /**
     * Estado de cada presentación de los productos activos frente a una política.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{host: string, port: int, database: string, server_id: int}  $identidad
     * @return list<array{producto: Producto, base: ?UnidadComercial, presentaciones: list<array{unidad: UnidadComercial, estado: 'aprobada'|'pendiente'|'desactualizada', operaciones: list<string>}>}>
     */
    public function revisar(array $politica, array $identidad): array
    {
        $escritas = $this->productosAprobados($politica, $identidad);

        return $this->almacen->simular(static fn (): array => $politica, function () use ($escritas): array {
            $resultado = [];
            foreach ($this->productos() as $producto) {
                $base = $producto->unidadesComerciales->first(static fn (UnidadComercial $unidad): bool => (bool) $unidad->es_unidad_base);
                $filas = [];
                foreach ($producto->unidadesComerciales as $unidad) {
                    try {
                        $regla = $base === null ? null : $this->politica->clasificacion($producto, $unidad, $base);
                    } catch (ValidationException) {
                        $regla = null;
                    }
                    $escrita = is_array($escritas[$producto->getKey()]['presentaciones'][$unidad->getKey()] ?? null);
                    $filas[] = [
                        'unidad' => $unidad,
                        'estado' => $regla !== null ? 'aprobada' : ($escrita ? 'desactualizada' : 'pendiente'),
                        'operaciones' => $regla['operaciones'] ?? [],
                    ];
                }
                $resultado[] = ['producto' => $producto, 'base' => $base, 'presentaciones' => $filas];
            }

            return $resultado;
        });
    }

    /**
     * Cambio que aprueba una presentación con el envase del producto y las operaciones indicadas.
     * Se calcula sobre la política más reciente en el momento de aplicarlo.
     *
     * @param  list<string>  $operaciones
     * @return Closure(array{version: string, entornos: list<array<string, mixed>>}): array{version: string, entornos: list<array<string, mixed>>}
     */
    public function cambioPresentacion(Producto $producto, UnidadComercial $base, UnidadComercial $unidad, string $envase, array $operaciones): Closure
    {
        $identidad = $this->identidad();
        $regla = $this->reglaPresentacion($unidad, $operaciones);
        $this->reglaProducto($producto, $base, $envase, [$unidad->getKey() => $regla]);

        return function (array $politica) use ($identidad, $producto, $base, $unidad, $envase, $regla): array {
            $anterior = $this->productosAprobados($politica, $identidad)[$producto->getKey()] ?? null;
            $vigente = is_array($anterior) && is_array($anterior['presentaciones'] ?? null)
                && (string) ($anterior['id_forma_farmaceutica'] ?? '') === (string) $producto->id_forma_farmaceutica
                && (string) ($anterior['id_unidad_base'] ?? '') === (string) $base->getKey();
            $presentaciones = $vigente ? $anterior['presentaciones'] : [];
            $presentaciones[$unidad->getKey()] = $regla;

            return $this->aplicar($politica, $identidad, [$producto->getKey() => $this->reglaProducto($producto, $base, $envase, $presentaciones)]);
        };
    }

    /**
     * @param  list<string>  $operaciones
     * @return array{operaciones: list<string>, permite_fraccionamiento: bool, factor_conversion_base: string, id_unidad_fraccionamiento: int|string|null}
     */
    public function reglaPresentacion(UnidadComercial $unidad, array $operaciones): array
    {
        if (array_diff($operaciones, ['compra', 'venta']) !== []) {
            throw new InvalidArgumentException('Las operaciones aprobadas solo pueden ser compra y venta.');
        }

        return [
            'operaciones' => array_values(array_intersect(['compra', 'venta'], $operaciones)),
            'permite_fraccionamiento' => $unidad->id_unidad_fraccionamiento !== null,
            'factor_conversion_base' => (string) $unidad->factor_conversion_base,
            'id_unidad_fraccionamiento' => $this->id($unidad->id_unidad_fraccionamiento),
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $presentaciones
     * @return array{id_forma_farmaceutica: int|string, id_unidad_base: int|string, tipo_envase_primario: string, presentaciones: array<int|string, array<string, mixed>>}
     */
    public function reglaProducto(Producto $producto, UnidadComercial $base, string $envase, array $presentaciones): array
    {
        if (! in_array($envase, self::ENVASES, true) || $presentaciones === [] || ! $base->es_unidad_base) {
            throw new InvalidArgumentException('El producto necesita un envase admitido, su unidad base y al menos una presentación aprobada.');
        }
        ksort($presentaciones);

        return [
            'id_forma_farmaceutica' => $this->id($producto->id_forma_farmaceutica),
            'id_unidad_base' => $this->id($base->getKey()),
            'tipo_envase_primario' => $envase,
            'presentaciones' => $presentaciones,
        ];
    }

    /**
     * Política con las reglas de productos cambiadas para esta instalación. Un valor null retira el producto.
     * Los bloques de otros entornos se conservan tal cual. La versión la sube el almacén al guardar.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{host: string, port: int, database: string, server_id: int}  $identidad
     * @param  array<int|string, array<string, mixed>|null>  $cambios
     * @return array{version: string, entornos: list<array<string, mixed>>}
     */
    public function aplicar(array $politica, array $identidad, array $cambios): array
    {
        $productos = $this->productosAprobados($politica, $identidad);
        foreach ($cambios as $id => $regla) {
            if ($regla === null) {
                unset($productos[$id]);
            } else {
                $productos[$id] = $regla;
            }
        }
        ksort($productos);
        $bloque = $identidad + ['productos' => $productos];
        $entornos = [];
        $reemplazado = false;
        foreach ($politica['entornos'] as $entorno) {
            if (! $this->coincide($entorno, $identidad)) {
                $entornos[] = $entorno;
            } elseif (! $reemplazado && $productos !== []) {
                $entornos[] = $bloque;
            }
            $reemplazado = $reemplazado || $this->coincide($entorno, $identidad);
        }
        if (! $reemplazado && $productos !== []) {
            $entornos[] = $bloque;
        }

        return ['version' => $politica['version'], 'entornos' => $entornos];
    }

    /** @return Collection<int, Producto> */
    private function productos(): Collection
    {
        return Producto::query()->where('estado', Producto::ACTIVE_STATUS)
            ->with(['unidadesComerciales' => static fn (HasMany $consulta): HasMany => $consulta
                ->orderBy('factor_conversion_base')->orderBy('id_unidad_comercial')])
            ->orderBy('nombre')->orderBy('id_producto')->get();
    }

    /** @param array{host: string, port: int, database: string, server_id: int} $identidad */
    private function coincide(mixed $entorno, array $identidad): bool
    {
        return is_array($entorno) && ($entorno['host'] ?? null) === $identidad['host']
            && (string) ($entorno['port'] ?? '') === (string) $identidad['port']
            && ($entorno['database'] ?? null) === $identidad['database'];
    }

    private function id(mixed $valor): int|string|null
    {
        if ($valor === null) {
            return null;
        }
        $texto = (string) $valor;

        return preg_match('/\A[1-9][0-9]{0,17}\z/', $texto) === 1 ? (int) $texto : $texto;
    }
}
