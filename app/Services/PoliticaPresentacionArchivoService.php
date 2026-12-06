<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Lee y escribe config/presentaciones.php para la instalación actual.
 * Solo consulta la base de datos: nunca la modifica.
 */
class PoliticaPresentacionArchivoService
{
    /** Tipos de envase primario que admite la política. */
    public const ENVASES = ['tableta', 'capsula', 'ampolla', 'vial', 'frasco', 'tubo', 'envase'];

    public function __construct(
        private readonly PoliticaPresentacionService $politica,
        private readonly Repository $config,
        private readonly ?string $archivo = null,
    ) {}

    public function archivo(): string
    {
        return $this->archivo ?? config_path('presentaciones.php');
    }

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
     * Política tal como está escrita en el archivo, sin pasar por la caché de configuración.
     *
     * @return array{version: string, entornos: list<array<string, mixed>>}
     */
    public function actual(): array
    {
        $politica = (static fn (string $ruta): mixed => require $ruta)($this->archivo());
        if (! is_array($politica) || ! is_string($politica['version'] ?? null)
            || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $politica['version']) !== 1
            || ! is_array($politica['entornos'] ?? null) || ! array_is_list($politica['entornos'])) {
            throw new RuntimeException('config/presentaciones.php no tiene el formato esperado (version y lista de entornos).');
        }

        return $politica;
    }

    /**
     * Reglas de productos escritas para esta instalación.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{host: string, port: int, database: string, server_id: int}  $identidad
     * @return array<int|string, array<string, mixed>>
     */
    public function productosAprobados(array $politica, array $identidad): array
    {
        $coincidencias = array_values(array_filter($politica['entornos'], fn (mixed $entorno): bool => $this->coincide($entorno, $identidad)));
        if (count($coincidencias) > 1) {
            throw new RuntimeException('config/presentaciones.php tiene más de un bloque para esta instalación. Deja solo uno antes de continuar.');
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
        $anterior = $this->config->get('presentaciones');
        $this->config->set('presentaciones', $politica);
        try {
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
        } finally {
            $this->config->set('presentaciones', $anterior);
        }
    }

    /**
     * @param  list<string>  $operaciones
     * @return array{operaciones: list<string>, permite_fraccionamiento: bool, factor_conversion_base: string, id_unidad_fraccionamiento: int|string|null}
     */
    public function reglaPresentacion(UnidadComercial $unidad, array $operaciones): array
    {
        if ($operaciones === [] || array_diff($operaciones, ['compra', 'venta']) !== []) {
            throw new InvalidArgumentException('Las operaciones aprobadas deben ser compra, venta o ambas.');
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
     * Nueva versión de la política con las reglas de esta instalación. Conserva los demás entornos tal cual.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{host: string, port: int, database: string, server_id: int}  $identidad
     * @param  array<int|string, array<string, mixed>>  $productos
     * @return array{version: string, entornos: list<array<string, mixed>>}
     */
    public function construir(array $politica, array $identidad, array $productos): array
    {
        ksort($productos);
        $bloque = $identidad + ['productos' => $productos];
        $entornos = [];
        $reemplazado = false;
        foreach ($politica['entornos'] as $entorno) {
            if (! $this->coincide($entorno, $identidad)) {
                $entornos[] = $entorno;
            } elseif (! $reemplazado) {
                $reemplazado = true;
                if ($productos !== []) {
                    $entornos[] = $bloque;
                }
            }
        }
        if (! $reemplazado && $productos !== []) {
            $entornos[] = $bloque;
        }
        [$mayor, $menor, $parche] = array_map('intval', explode('.', $politica['version']));

        return ['version' => $mayor.'.'.$menor.'.'.($parche + 1), 'entornos' => $entornos];
    }

    /**
     * Código PHP del archivo. Los nombres solo se escriben como comentarios de referencia.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{productos?: array<int|string, string>, presentaciones?: array<int|string, string>}  $nombres
     */
    public function codigo(array $politica, array $nombres = []): string
    {
        $l = ['<?php', '', '/**',
            ' * Política versionada: sin aprobaciones implícitas ni identificadores copiados entre entornos.',
            ' * Cada entorno se aprueba con sus ID reales mediante: php artisan presentaciones:politica --aprobar',
            ' *',
            ' * @var array{version: string, entornos: list<array{',
            ' *     host: string, port: int, database: string, server_id: int,',
            ' *     productos: array<int, array{',
            ' *         id_forma_farmaceutica: int, id_unidad_base: int, tipo_envase_primario: string,',
            ' *         presentaciones: array<int, array{',
            " *             operaciones: list<'compra'|'venta'>, permite_fraccionamiento: bool,",
            ' *             factor_conversion_base: string, id_unidad_fraccionamiento: int|null',
            ' *         }>',
            ' *     }>',
            ' * }>} $politica',
            ' */',
            '$politica = [',
            "    'version' => ".$this->valor($politica['version']).',',
        ];
        if ($politica['entornos'] === []) {
            $l[] = "    'entornos' => [],";
        } else {
            $l[] = "    'entornos' => [";
            foreach ($politica['entornos'] as $entorno) {
                $l[] = '        [';
                foreach (['host', 'port', 'database', 'server_id'] as $campo) {
                    $l[] = '            '.$this->valor($campo).' => '.$this->valor($entorno[$campo] ?? null).',';
                }
                $l[] = "            'productos' => [";
                foreach ($entorno['productos'] ?? [] as $idProducto => $producto) {
                    if (isset($nombres['productos'][$idProducto])) {
                        $l[] = '                // '.$this->comentario($nombres['productos'][$idProducto]);
                    }
                    $l[] = '                '.$this->valor($idProducto).' => [';
                    foreach (['id_forma_farmaceutica', 'id_unidad_base', 'tipo_envase_primario'] as $campo) {
                        $l[] = '                    '.$this->valor($campo).' => '.$this->valor($producto[$campo] ?? null).',';
                    }
                    $l[] = "                    'presentaciones' => [";
                    foreach ($producto['presentaciones'] ?? [] as $idUnidad => $regla) {
                        $partes = [];
                        foreach (['operaciones', 'permite_fraccionamiento', 'factor_conversion_base', 'id_unidad_fraccionamiento'] as $campo) {
                            $partes[] = $this->valor($campo).' => '.$this->valor($regla[$campo] ?? null);
                        }
                        $nota = isset($nombres['presentaciones'][$idUnidad]) ? ' // '.$this->comentario($nombres['presentaciones'][$idUnidad]) : '';
                        $l[] = '                        '.$this->valor($idUnidad).' => ['.implode(', ', $partes).'],'.$nota;
                    }
                    $l[] = '                    ],';
                    $l[] = '                ],';
                }
                $l[] = '            ],';
                $l[] = '        ],';
            }
            $l[] = '    ],';
        }
        $l[] = '];';
        $l[] = '';
        $l[] = 'return $politica;';

        return implode("\n", $l)."\n";
    }

    /**
     * Escribe el archivo de forma atómica y comprueba que se lee exactamente igual.
     *
     * @param  array{version: string, entornos: list<array<string, mixed>>}  $politica
     * @param  array{productos?: array<int|string, string>, presentaciones?: array<int|string, string>}  $nombres
     */
    public function escribir(array $politica, array $nombres = []): void
    {
        $destino = $this->archivo();
        $temporal = $destino.'.tmp';
        try {
            if (file_put_contents($temporal, $this->codigo($politica, $nombres), LOCK_EX) === false) {
                throw new RuntimeException('No se pudo escribir '.$temporal.'.');
            }
            if ((static fn (string $ruta): mixed => require $ruta)($temporal) !== $politica) {
                throw new RuntimeException('El archivo generado no coincide con la política aprobada. No se modificó config/presentaciones.php.');
            }
            if (! rename($temporal, $destino)) {
                throw new RuntimeException('No se pudo reemplazar '.$destino.'.');
            }
        } finally {
            if (is_file($temporal)) {
                unlink($temporal);
            }
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($destino, true);
        }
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

    private function valor(mixed $valor): string
    {
        return match (true) {
            $valor === null => 'null',
            is_bool($valor) => $valor ? 'true' : 'false',
            is_int($valor) => (string) $valor,
            is_string($valor) => var_export($valor, true),
            is_array($valor) && array_is_list($valor) => '['.implode(', ', array_map($this->valor(...), $valor)).']',
            default => throw new InvalidArgumentException('Valor no admitido en la política.'),
        };
    }

    private function comentario(string $texto): string
    {
        return trim(str_replace('?>', '? >', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto)));
    }
}
