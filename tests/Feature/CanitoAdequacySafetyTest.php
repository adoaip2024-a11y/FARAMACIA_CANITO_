<?php

namespace Tests\Feature;

use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CanitoAdequacySafetyTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('Estas pruebas no permiten conectar a bases de datos.'),
                'canito_offline',
                '',
                ['driver' => 'mysql', 'name' => $name],
            ));
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_every_stage_stops_before_operations_without_verified_backup(): void
    {
        $original = getenv('CANITO_BACKUP_EVIDENCE');
        putenv('CANITO_BACKUP_EVIDENCE');

        try {
            foreach (CanitoSchemaAdequacy::definition()['stages'] as $stage) {
                $called = false;

                try {
                    CanitoSchemaAdequacy::run($stage.'.php', function () use (&$called): void {
                        $called = true;
                    }, static fn () => null);
                    $this->fail('Una etapa no bloqueó la ausencia de respaldo.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('respaldo', $exception->getMessage());
                }

                $this->assertFalse($called);
            }
        } finally {
            putenv($original === false ? 'CANITO_BACKUP_EVIDENCE' : 'CANITO_BACKUP_EVIDENCE='.$original);
        }
    }

    public function test_backup_evidence_requires_a_matching_dump_and_separate_restore_report(): void
    {
        [$manifest] = $this->evidence();
        CanitoSchemaAdequacy::verifyBackupEvidence($manifest, 'farmacia');

        $this->addToAssertionCount(1);
    }

    public function test_a_changed_backup_is_rejected(): void
    {
        [$manifest, $evidence] = $this->evidence();
        file_put_contents($evidence['backup_file'], 'contenido modificado');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SHA-256');

        CanitoSchemaAdequacy::verifyBackupEvidence($manifest, 'farmacia');
    }

    public function test_restoring_over_the_source_database_is_not_accepted_as_verification(): void
    {
        [$manifest, $evidence] = $this->evidence();
        $evidence['restored_database'] = 'FARMACIA';
        file_put_contents($manifest, json_encode($evidence, JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('restauración separada');

        CanitoSchemaAdequacy::verifyBackupEvidence($manifest, 'farmacia');
    }

    public function test_unverified_restore_is_rejected(): void
    {
        [$manifest, $evidence] = $this->evidence();
        $evidence['restore_verified'] = false;
        file_put_contents($manifest, json_encode($evidence, JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);

        CanitoSchemaAdequacy::verifyBackupEvidence($manifest, 'farmacia');
    }

    public function test_conflicting_old_and_new_table_names_stop_before_rename(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('detalle_venta')->andReturnTrue();
        Schema::shouldReceive('hasTable')->once()->with('detalle-venta')->andReturnTrue();
        DB::shouldReceive('statement')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dos versiones');

        CanitoSchemaAdequacy::renameSalesTables();
    }

    public function test_barcode_retirement_stops_if_products_were_added(): void
    {
        Schema::shouldReceive('table')->never();
        $query = Mockery::mock();
        $query->shouldReceive('exists')->once()->andReturnTrue();
        DB::shouldReceive('table')->once()->with('producto')->andReturn($query);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mapa explícito');

        CanitoSchemaAdequacy::retireProductBarcode();
    }

    public function test_sql_comparison_preserves_the_case_of_state_values(): void
    {
        $this->assertSame(
            CanitoSchemaAdequacy::canonicalSql('CHAR_LENGTH(TRIM(nombre)) > 0'),
            CanitoSchemaAdequacy::canonicalSql('char_length( trim( nombre ) )>0'),
        );
        $this->assertNotSame(
            CanitoSchemaAdequacy::canonicalSql("estado IN ('ACTIVO')"),
            CanitoSchemaAdequacy::canonicalSql("estado IN ('activo')"),
        );
        $this->assertSame(
            CanitoSchemaAdequacy::canonicalSql("estado IN ('ACTIVO')"),
            CanitoSchemaAdequacy::canonicalSql("((estado IN ('ACTIVO')))"),
        );
    }

    public function test_dependency_order_and_foreign_key_types_match_the_approved_design(): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        $tables = $definition['tables'];
        $names = array_keys($tables);
        $foreignKeys = 0;
        $compositeKeys = 0;
        $checks = 0;
        $uniques = 0;

        $this->assertCount(28, $tables);
        $this->assertCount(29, $definition['baseline_migrations']);
        $this->assertCount(12, $definition['stages']);
        $sorted = $definition['stages'];
        sort($sorted);
        $this->assertSame($sorted, $definition['stages']);

        foreach ($tables as $table => $specification) {
            $checks += count($specification['checks']);
            $uniques += count($specification['uniques']);

            foreach ($specification['foreign_keys'] as $key) {
                $foreignKeys++;
                $compositeKeys += count($key['columns']) > 1 ? 1 : 0;
                $this->assertLessThanOrEqual(array_search($table, $names, true), array_search($key['table'], $names, true));

                foreach ($key['columns'] as $position => $column) {
                    $this->assertSame(
                        $specification['columns'][$column]['type'],
                        $tables[$key['table']]['columns'][$key['references'][$position]]['type'],
                    );
                }
            }
        }

        $this->assertSame(42, $foreignKeys);
        $this->assertSame(3, $compositeKeys);
        $this->assertSame(118, $checks);
        $this->assertSame(25, $uniques);
        $this->assertSame('i', $tables['detalle_movimiento_presentacion']['columns']['cantidad']['type']);
        $this->assertSame('q', $tables['existencia_presentacion']['columns']['cantidad']['type']);
        $this->assertSame(['id_proveedor', 'nro_documento'], $tables['compra']['uniques']['uq_compra_documento']);
        $this->assertSame(['nro_comprobante'], $tables['venta']['uniques']['uq_venta_comprobante']);
        $this->assertArrayNotHasKey('remember_token', $tables['usuario']['columns']);
        $this->assertArrayNotHasKey('cod_barra', $tables['producto']['columns']);
        $this->assertNotContains(['id_venta'], array_values($tables['movimiento_presentacion']['uniques']));
    }

    public function test_automatic_rollback_is_blocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback automático deshabilitado');

        CanitoSchemaAdequacy::refuseRollback();
    }

    public function test_signed_quantities_and_base_expression_compile_without_a_database(): void
    {
        $connection = new MySqlConnection(
            static fn () => throw new LogicException('No se permite abrir PDO en esta comprobación.'),
            'canito_offline',
            '',
            ['driver' => 'mysql', 'version' => '10.11.16-MariaDB', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
        );
        $connection->setSchemaGrammar(new MariaDbGrammar($connection));
        $sql = [];

        foreach (['detalle_movimiento_presentacion', 'existencia_presentacion', 'unidad_comercial'] as $table) {
            $blueprint = new Blueprint($connection, $table, static function (Blueprint $blueprint) use ($table): void {
                $blueprint->create();
                CanitoSchemaAdequacy::defineApprovedColumns($blueprint, $table);
            });
            $sql[$table] = implode('; ', $blueprint->toSql());
        }

        $this->assertMatchesRegularExpression('/`cantidad` bigint not null/', $sql['detalle_movimiento_presentacion']);
        $this->assertMatchesRegularExpression('/`cantidad` bigint unsigned not null/', $sql['existencia_presentacion']);
        $this->assertStringContainsString('CASE WHEN `es_unidad_base` = 1 THEN `id_producto` ELSE NULL END', $sql['unidad_comercial']);
        $this->assertStringContainsString('stored', $sql['unidad_comercial']);
    }

    /** @return array{string, array<string, mixed>} */
    private function evidence(): array
    {
        $backup = $this->temporaryFile('respaldo sintético de prueba; no contiene datos reales');
        $report = $this->temporaryFile('informe sintético de restauración para esta prueba');
        $evidence = [
            'database' => 'farmacia',
            'backup_file' => $backup,
            'backup_sha256' => hash_file('sha256', $backup),
            'restore_report_file' => $report,
            'restore_report_sha256' => hash_file('sha256', $report),
            'restore_verified' => true,
            'restored_database' => 'farmacia_verificacion_prueba',
            'verified_at' => date(DATE_ATOM),
            'verified_by' => 'prueba automatizada',
            'writers_stopped' => true,
            'protected_rows_sha256' => array_fill_keys(['empleado', 'rol', 'usuario'], str_repeat('0', 64)),
        ];

        return [$this->temporaryFile(json_encode($evidence, JSON_THROW_ON_ERROR)), $evidence];
    }

    private function temporaryFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'canito_test_');

        if ($file === false) {
            throw new RuntimeException('No se pudo preparar un archivo temporal de prueba.');
        }

        $this->temporaryFiles[] = $file;
        file_put_contents($file, $contents);

        return $file;
    }
}
