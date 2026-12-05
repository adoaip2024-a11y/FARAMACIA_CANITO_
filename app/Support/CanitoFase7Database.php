<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

class CanitoFase7Database extends CanitoFase6Database
{
    private array $phase5Before = [];

    protected function sourceDatabase(): string
    {
        return self::PHASE6_COPY;
    }

    protected function expectedSourceRecords(): int
    {
        return 198;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase7_concurrency.ps1';
    }

    public function prepareCopy(): void
    {
        $this->phase5Before = $this->snapshotPreservedDatabase(self::PHASE5_COPY);
        if ($this->phase5Before['records'] !== 111 || $this->phase5Before['migrations'] !== 41 || count($this->phase5Before['tables']) !== 37) {
            throw new RuntimeException('La copia protegida de fase 5 cambió.');
        }
        $this->report['phase5_preserved_before'] = $this->phase5Before;
        parent::prepareCopy();
        $this->report['phase'] = 7;
    }

    public static function assertPhase7ApplicationSql(string $sql, array $tables): void
    {
        CanitoFase4Database::assertApplicationSql($sql, $tables);
        if (preg_match('/\A\s*(insert\s+into|update)\s+(\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $match) === 1) {
            $table = trim($match[2], chr(96));
            $insert = ['proveedor', 'compra', 'detalle_compra', 'producto', 'unidad_comercial', 'lote', 'existencia_presentacion',
                'movimiento_presentacion', 'detalle_movimiento_presentacion', 'nota_ingreso', 'detalle_ingreso', 'nota_egreso', 'detalle_egreso'];
            $update = ['proveedor', 'compra', 'unidad_comercial', 'lote', 'existencia_presentacion', 'nota_ingreso', 'nota_egreso'];
            if (! in_array($table, strtolower($match[1]) === 'update' ? $update : $insert, true)) {
                throw new RuntimeException('Fase 7: escritura fuera de las pruebas sintéticas de Compras e Inventario.');
            }
        }
    }

    protected function assertScopedSql(string $sql, array $tables): void
    {
        self::assertPhase7ApplicationSql($sql, $tables);
    }

    public function bootApplication(): Application
    {
        $app = parent::bootApplication();
        $app->instance(self::class, $this);

        return $app;
    }

    public static function assertSeederScope(): void
    {
        if (! app()->bound(self::class)) {
            throw new RuntimeException('Los seeders de Compras requieren el ejecutor privado y una base desechable nueva de fase 7.');
        }
        $context = app(self::class);
        $identity = $context->verifyTargetIdentity();
        if ($identity['db'] !== $context->database() || $context->connection()->getDatabaseName() !== $context->database()) {
            throw new RuntimeException('Destino del seeder distinto de la base desechable autorizada.');
        }
    }

    public function finish(): void
    {
        parent::finish();
        if ($this->phase5Before !== []) {
            $after = $this->snapshotPreservedDatabase(self::PHASE5_COPY);
            $this->report['phase5_preserved_after'] = $after;
            $this->report['phase5_preserved_unchanged'] = $after === $this->phase5Before;
            if (! $this->report['phase5_preserved_unchanged']) {
                throw new RuntimeException('Cambió la copia protegida de fase 5. Se detiene sin reparación.');
            }
        }
        $this->report['queries'] = $this->queries;
    }
}
