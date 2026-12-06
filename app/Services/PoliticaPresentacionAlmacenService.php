<?php

namespace App\Services;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Guarda las aprobaciones de presentaciones de esta instalación en un archivo de datos, fuera de la base de datos.
 * Mientras ese archivo no exista se usa config/presentaciones.php, así que las aprobaciones anteriores se conservan.
 * El archivo se lee en cada petición: los cambios se aplican sin regenerar la caché de configuración.
 */
#[Singleton]
class PoliticaPresentacionAlmacenService
{
    /** @var array{version: string, entornos: list<array<string, mixed>>}|null */
    private ?array $simulada = null;

    public function __construct(
        private readonly Repository $config,
        private readonly ?string $ruta = null,
    ) {}

    public function ruta(): string
    {
        return $this->ruta ?? storage_path('app/private/politica-presentaciones.json');
    }

    public function enArchivo(): bool
    {
        return is_file($this->ruta());
    }

    /** Indica si el archivo existe pero no se puede usar: en ese caso no hay ninguna presentación aprobada. */
    public function danado(): bool
    {
        return $this->enArchivo() && $this->leerArchivo() === null;
    }

    /**
     * Política vigente. Un archivo dañado no aprueba nada.
     *
     * @return array{version: string, entornos: list<array<string, mixed>>}
     */
    public function leer(): array
    {
        if ($this->simulada !== null) {
            return $this->simulada;
        }
        if (! $this->enArchivo()) {
            $politica = $this->config->get('presentaciones');

            return $this->valida($politica) ? $politica : $this->cerrada();
        }
        $politica = $this->leerArchivo();
        if ($politica === null) {
            Log::error('El archivo de aprobaciones de presentaciones no es válido; ninguna presentación queda aprobada.');

            return $this->cerrada();
        }

        return $politica;
    }

    /**
     * Ejecuta la operación viendo la política con el cambio aplicado, sin guardarlo.
     *
     * @template T
     *
     * @param  callable(array{version: string, entornos: list<array<string, mixed>>}): array{version: string, entornos: list<array<string, mixed>>}  $cambio
     * @param  callable(): T  $operacion
     * @return T
     */
    public function simular(callable $cambio, callable $operacion): mixed
    {
        $anterior = $this->simulada;
        $this->simulada = $cambio($this->leer());
        try {
            return $operacion();
        } finally {
            $this->simulada = $anterior;
        }
    }

    /**
     * Aplica el cambio sobre la política más reciente, con bloqueo exclusivo, y la guarda de forma atómica.
     * Sube la versión solo si cambian las aprobaciones.
     *
     * @param  callable(array{version: string, entornos: list<array<string, mixed>>}): array{version: string, entornos: list<array<string, mixed>>}  $cambio
     * @return array{version: string, entornos: list<array<string, mixed>>}
     */
    public function guardar(callable $cambio): array
    {
        $ruta = $this->ruta();
        $directorio = dirname($ruta);
        if (! is_dir($directorio) && ! @mkdir($directorio, 0775, true) && ! is_dir($directorio)) {
            throw $this->error('No se pudo preparar la carpeta de aprobaciones.');
        }
        $bloqueo = @fopen($ruta.'.lock', 'c');
        if ($bloqueo === false || ! flock($bloqueo, LOCK_EX)) {
            throw $this->error('No se pudo bloquear el archivo de aprobaciones. Inténtalo nuevamente.');
        }
        try {
            if ($this->danado()) {
                throw $this->error('El archivo de aprobaciones está dañado. Restáuralo antes de aprobar presentaciones.');
            }
            $simulada = $this->simulada;
            $this->simulada = null;
            try {
                $actual = $this->leer();
            } finally {
                $this->simulada = $simulada;
            }
            $nueva = $cambio($actual);
            if (! $this->valida($nueva)) {
                throw $this->error('La aprobación calculada no tiene el formato esperado.');
            }
            if ($nueva['entornos'] === $actual['entornos'] && $this->enArchivo()) {
                return $actual;
            }
            $nueva['version'] = $nueva['entornos'] === $actual['entornos'] ? $actual['version'] : $this->siguiente($actual['version']);
            $this->escribir($ruta, $nueva);

            return $nueva;
        } finally {
            flock($bloqueo, LOCK_UN);
            fclose($bloqueo);
        }
    }

    /** @param array{version: string, entornos: list<array<string, mixed>>} $politica */
    private function escribir(string $ruta, array $politica): void
    {
        try {
            $json = json_encode($politica, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        } catch (JsonException) {
            throw $this->error('No se pudo preparar el archivo de aprobaciones.');
        }
        $temporal = $ruta.'.'.bin2hex(random_bytes(4)).'.tmp';
        try {
            if (file_put_contents($temporal, $json, LOCK_EX) === false
                || json_decode((string) file_get_contents($temporal), true) !== $politica) {
                throw $this->error('No se pudo escribir el archivo de aprobaciones.');
            }
            $reemplazado = false;
            for ($intento = 0; $intento < 5 && ! $reemplazado; $intento++) {
                $reemplazado = @rename($temporal, $ruta);
                if (! $reemplazado) {
                    usleep(50_000);
                }
            }
            if (! $reemplazado) {
                throw $this->error('No se pudo reemplazar el archivo de aprobaciones. Inténtalo nuevamente.');
            }
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /** @return array{version: string, entornos: list<array<string, mixed>>}|null */
    private function leerArchivo(): ?array
    {
        $contenido = @file_get_contents($this->ruta());
        try {
            $politica = is_string($contenido) ? json_decode($contenido, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $politica = null;
        }

        return $this->valida($politica) ? $politica : null;
    }

    /** @phpstan-assert-if-true array{version: string, entornos: list<array<string, mixed>>} $politica */
    private function valida(mixed $politica): bool
    {
        return is_array($politica) && is_string($politica['version'] ?? null)
            && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $politica['version']) === 1
            && is_array($politica['entornos'] ?? null) && array_is_list($politica['entornos']);
    }

    /** @return array{version: string, entornos: list<array<string, mixed>>} */
    private function cerrada(): array
    {
        return ['version' => '0.0.0', 'entornos' => []];
    }

    private function siguiente(string $version): string
    {
        [$mayor, $menor, $parche] = array_map('intval', explode('.', $version));

        return $mayor.'.'.$menor.'.'.($parche + 1);
    }

    private function error(string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['politica' => $mensaje]);
    }
}
