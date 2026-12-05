<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

class CanitoFase8Database extends CanitoFase7Database
{
    private array $phase6Before = [];

    protected function sourceDatabase(): string
    {
        return self::PHASE7_COPY;
    }

    protected function expectedSourceRecords(): int
    {
        return 257;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase8_concurrency.ps1';
    }

    public function prepareCopy(): void
    {
        $this->phase6Before = $this->snapshotPreservedDatabase(self::PHASE6_COPY);
        if ($this->phase6Before['records'] !== 198 || $this->phase6Before['migrations'] !== 41 || count($this->phase6Before['tables']) !== 37) {
            throw new RuntimeException('La copia protegida de fase 6 cambió.');
        }
        $this->report['phase6_preserved_before'] = $this->phase6Before;
        parent::prepareCopy();
        $this->report['phase'] = 8;
    }

    public static function assertPhase8ApplicationSql(string $sql, array $tables): void
    {
        CanitoFase4Database::assertApplicationSql($sql, $tables);
        if (preg_match('/\A\s*(insert\s+into|update)\s+(\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $match) === 1) {
            $table = trim($match[2], chr(96));
            $insert = ['cliente', 'tipo_pago', 'venta', 'detalle_venta', 'detalle_venta_lote', 'detalle_pago', 'forma_farmaceutica',
                'proveedor', 'compra', 'detalle_compra', 'producto', 'unidad_comercial', 'lote', 'existencia_presentacion', 'movimiento_presentacion',
                'detalle_movimiento_presentacion', 'nota_ingreso', 'detalle_ingreso', 'nota_egreso', 'detalle_egreso'];
            $update = ['venta', 'compra', 'producto', 'unidad_comercial', 'lote', 'existencia_presentacion', 'nota_ingreso', 'nota_egreso', 'tipo_pago'];
            if (! in_array($table, strtolower($match[1]) === 'update' ? $update : $insert, true)) {
                throw new RuntimeException('Fase 8: escritura fuera de los fixtures y ventas autorizadas de la base desechable.');
            }
        }
    }

    protected function assertScopedSql(string $sql, array $tables): void
    {
        self::assertPhase8ApplicationSql($sql, $tables);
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
            throw new RuntimeException('Los seeders de Ventas requieren el ejecutor privado y una base nueva de fase 8.');
        }
        $context = app(self::class);
        $identity = $context->verifyTargetIdentity();
        if ($identity['db'] !== $context->database() || $context->connection()->getDatabaseName() !== $context->database()) {
            throw new RuntimeException('Destino de seeder no autorizado.');
        }
    }

    public function finish(): void
    {
        parent::finish();
        if ($this->phase6Before !== []) {
            $after = $this->snapshotPreservedDatabase(self::PHASE6_COPY);
            $this->report['phase6_preserved_after'] = $after;
            $this->report['phase6_preserved_unchanged'] = $after === $this->phase6Before;
            if (! $this->report['phase6_preserved_unchanged']) {
                throw new RuntimeException('Cambió la copia protegida de fase 6. Se detiene sin reparación.');
            }
        }
        $this->report['queries'] = $this->queries;
    }
}
