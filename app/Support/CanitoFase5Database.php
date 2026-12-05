<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;

class CanitoFase5Database extends CanitoFase4Database
{
    private array $originalBefore = [];

    private readonly int $expectedPid;

    public function __construct(#[\SensitiveParameter] array $profile)
    {
        if (! is_int($profile['expected_pid'] ?? null) || $profile['expected_pid'] <= 0) {
            throw new RuntimeException('Se requiere el PID real descubierto y verificado de 3317.');
        }
        $this->expectedPid = $profile['expected_pid'];
        parent::__construct($profile);
    }

    protected function sourceDatabase(): string
    {
        return self::PHASE4_COPY;
    }

    protected function expectedSourceRecords(): int
    {
        return 99;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase5_concurrency.ps1';
    }

    public function identity(PDO $pdo, string $database): array
    {
        $identity = parent::identity($pdo, $database);
        $file = 'D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid';
        if (! is_readable($file) || trim((string) file_get_contents($file)) !== (string) $this->expectedPid) {
            throw new RuntimeException('El PID de 3317 cambió; se detiene sin reconexión ni reintento.');
        }

        return $identity + ['os_pid' => $this->expectedPid];
    }

    public function prepareCopy(): void
    {
        $this->originalBefore = $this->snapshotOriginalSource();
        $this->report['other_preserved_before'] = $this->originalBefore;
        if (count($this->originalBefore['tables']) !== 37 || $this->originalBefore['migrations'] !== 41
            || $this->originalBefore['records'] !== 83) {
            throw new RuntimeException('La copia original no coincide con su línea base protegida.');
        }
        parent::prepareCopy();
        if ($this->report['initial_copy']['records'] !== $this->expectedSourceRecords()) {
            throw new RuntimeException('La copia de origen no conserva el número de registros aprobado.');
        }
        $this->report['phase'] = 5;
        $this->report['credential_scope'] = 'Credencial DPAPI existente; READ_ONLY ADMIN preexistente; sin nuevas cuentas ni concesiones.';
    }

    public static function assertPhase5ApplicationSql(string $sql, array $tables): void
    {
        parent::assertApplicationSql($sql, $tables);
        if (preg_match('/\A\s*(insert\s+into|update)\s+(\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $match) === 1) {
            $table = trim($match[2], chr(96));
            if (! in_array($table, ['producto', 'unidad_comercial'], true)
                || (strtolower($match[1]) === 'update' && $table !== 'unidad_comercial')) {
                throw new RuntimeException('Fase 5: solo se admiten altas sintéticas de producto/unidad y edición de unidad_comercial. Inventario y movimientos son inmutables.');
            }
        }
    }

    public function bootApplication(): Application
    {
        $application = parent::bootApplication();
        $tables = array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']);
        $auxiliary = ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];
        $this->connection()->beforeExecuting(function (string $sql) use ($tables, $auxiliary): void {
            $this->assertScopedSql($sql, array_merge($tables, $auxiliary));
        });

        return $application;
    }

    protected function assertScopedSql(string $sql, array $tables): void
    {
        self::assertPhase5ApplicationSql($sql, $tables);
    }

    public function concurrent(string $mode, array $payloads): array
    {
        if (! in_array($mode, ['create', 'update'], true)) {
            throw new RuntimeException('Fase 5 solo admite concurrencia de altas y ediciones de presentaciones.');
        }

        return parent::concurrent($mode, $payloads);
    }

    public function finish(): void
    {
        parent::finish();
        if ($this->originalBefore !== []) {
            $after = $this->snapshotOriginalSource();
            $this->report['other_preserved_after'] = $after;
            $this->report['other_preserved_unchanged'] = $after === $this->originalBefore;
            if (! $this->report['other_preserved_unchanged']) {
                throw new RuntimeException('Cambió la otra copia protegida. No se repara ni se reintenta.');
            }
        }
        $this->report['queries'] = $this->queries;
    }
}
