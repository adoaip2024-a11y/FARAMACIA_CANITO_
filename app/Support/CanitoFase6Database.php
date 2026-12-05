<?php

namespace App\Support;

use RuntimeException;

class CanitoFase6Database extends CanitoFase5Database
{
    private array $phase4Before = [];

    protected function sourceDatabase(): string
    {
        return self::PHASE5_COPY;
    }

    protected function expectedSourceRecords(): int
    {
        return 111;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase6_concurrency.ps1';
    }

    public function prepareCopy(): void
    {
        $this->phase4Before = $this->snapshotPreservedDatabase(self::PHASE4_COPY);
        if ($this->phase4Before['records'] !== 99 || $this->phase4Before['migrations'] !== 41 || count($this->phase4Before['tables']) !== 37) {
            throw new RuntimeException('La copia protegida de fase 4 cambió.');
        }
        $this->report['phase4_preserved_before'] = $this->phase4Before;
        parent::prepareCopy();
        $this->report['phase'] = 6;
    }

    public static function assertPhase6ApplicationSql(string $sql, array $tables): void
    {
        CanitoFase4Database::assertApplicationSql($sql, $tables);
        if (preg_match('/\A\s*(insert\s+into|update)\s+(\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $match) === 1) {
            $table = trim($match[2], chr(96));
            $insert = ['producto', 'unidad_comercial', 'lote', 'existencia_presentacion', 'movimiento_presentacion',
                'detalle_movimiento_presentacion', 'nota_ingreso', 'detalle_ingreso', 'nota_egreso', 'detalle_egreso'];
            $update = ['unidad_comercial', 'lote', 'existencia_presentacion', 'nota_ingreso', 'nota_egreso'];
            if (! in_array($table, strtolower($match[1]) === 'update' ? $update : $insert, true)) {
                throw new RuntimeException('Fase 6: escritura fuera de los registros sintéticos de inventario autorizados.');
            }
        }
    }

    protected function assertScopedSql(string $sql, array $tables): void
    {
        self::assertPhase6ApplicationSql($sql, $tables);
    }

    public function finish(): void
    {
        parent::finish();
        if ($this->phase4Before !== []) {
            $after = $this->snapshotPreservedDatabase(self::PHASE4_COPY);
            $this->report['phase4_preserved_after'] = $after;
            $this->report['phase4_preserved_unchanged'] = $after === $this->phase4Before;
            if (! $this->report['phase4_preserved_unchanged']) {
                throw new RuntimeException('Cambió la copia protegida de fase 4. No se repara ni se reintenta.');
            }
        }
        $this->report['queries'] = $this->queries;
    }
}
