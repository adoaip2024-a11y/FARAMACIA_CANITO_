<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CanitoCheckExpression;
use App\Support\CanitoExecutionFence;
use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class CanitoCorrectionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('Pruebas offline: conexión real prohibida.'),
                'canito_offline', '', ['driver' => 'mysql', 'name' => $name],
            ));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function mariaDbExpressions(): iterable
    {
        $definition = require dirname(__DIR__, 2).'/database/canito_schema.php';
        foreach (['unidad_comercial' => ['ck_uc_base_fraccionamiento', 'ck_uc_precio_habilitado'],
            'movimiento_presentacion' => ['ck_mp_documento']] as $table => $checks) {
            foreach ($checks as $name) {
                $original = $definition['tables'][$table]['checks'][$name];
                yield $name => [$original, strtolower(str_replace(['(', ')'], '', str_replace(
                    ["'COMPRA'", "'VENTA'", "'INGRESO'", "'EGRESO'", "'APERTURA'"],
                    ['__COMPRA__', '__VENTA__', '__INGRESO__', '__EGRESO__', '__APERTURA__'], $original)))];
            }
        }
    }

    #[DataProvider('mariaDbExpressions')]
    public function test_mariadb_parenthesis_serialization_is_structurally_equivalent(string $original, string $serialized): void
    {
        foreach (['COMPRA', 'VENTA', 'INGRESO', 'EGRESO', 'APERTURA'] as $literal) {
            $serialized = str_replace(strtolower('__'.$literal.'__'), "'".$literal."'", $serialized);
        }
        $this->assertSame(CanitoCheckExpression::canonical($original), CanitoCheckExpression::canonical($serialized));
    }

    public function test_precedence_and_literal_bytes_are_not_discarded(): void
    {
        $this->assertNotSame(CanitoCheckExpression::canonical('(a OR b) AND c'), CanitoCheckExpression::canonical('a OR b AND c'));
        $this->assertNotSame(CanitoCheckExpression::canonical("BINARY estado IN ('ACTIVO')"), CanitoCheckExpression::canonical("BINARY estado IN ('ACTIVO ')"));
        $this->assertNotSame(CanitoCheckExpression::canonical("estado = 'ACTIVO'"), CanitoCheckExpression::canonical("estado = 'activo'"));
        $this->assertSame(CanitoCheckExpression::canonical('a AND (b AND c)'), CanitoCheckExpression::canonical('(a AND b) AND c'));
        $this->assertSame(
            CanitoCheckExpression::canonical("BINARY estado IN ('ACTIVO', 'INACTIVO')"),
            CanitoCheckExpression::canonical("cast(estado as char charset binary) in ('ACTIVO','INACTIVO')"),
        );
    }

    public function test_post_verification_accepts_mariadb_serialized_checks_without_any_write(): void
    {
        $specification = CanitoSchemaAdequacy::definition()['tables']['unidad_comercial'];
        DB::shouldReceive('statement')->never();
        DB::shouldReceive('select')->andReturnUsing(static function (string $sql) use ($specification): array {
            $rows = [];
            if (str_contains($sql, 'CHECK_CONSTRAINTS')) {
                foreach ($specification['checks'] as $name => $expression) {
                    if (in_array($name, ['ck_uc_base_fraccionamiento', 'ck_uc_precio_habilitado'], true)) {
                        $expression = str_replace(['(', ')'], '', $expression);
                    }
                    $expression = preg_replace('/BINARY (\S+) /', 'cast($1 as char charset binary) ', $expression);
                    $rows[] = (object) ['name' => $name, 'expression' => $expression];
                }
            } elseif (str_contains($sql, 'STATISTICS')) {
                foreach (array_merge(['PRIMARY' => [$specification['primary']]], $specification['uniques']) as $name => $columns) {
                    foreach ($columns as $column) {
                        $rows[] = (object) ['name' => $name, 'col' => $column, 'non_unique' => 0, 'prefix_length' => null];
                    }
                }
            } elseif (str_contains($sql, 'KEY_COLUMN_USAGE')) {
                foreach ($specification['foreign_keys'] as $name => $key) {
                    foreach ($key['columns'] as $position => $column) {
                        $rows[] = (object) ['source_table' => 'unidad_comercial', 'name' => $name, 'source_column' => $column,
                            'target_table' => $key['table'], 'target_column' => $key['references'][$position],
                            'delete_rule' => 'RESTRICT', 'update_rule' => 'RESTRICT'];
                    }
                }
            } else {
                throw new LogicException('Consulta no prevista.');
            }

            return $rows;
        });
        (new ReflectionMethod(CanitoSchemaAdequacy::class, 'verifyTableConstraints'))->invoke(null, 'unidad_comercial');
        $this->addToAssertionCount(1);
    }

    public function test_all_approved_checks_and_generated_expression_are_supported(): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        $counts = ['tables' => count($definition['tables']), 'fk' => 0, 'unique' => 0, 'check' => 0];
        foreach ($definition['tables'] as $table) {
            $counts['fk'] += count($table['foreign_keys']);
            $counts['unique'] += count($table['uniques']);
            $counts['check'] += count($table['checks']);
            foreach ($table['checks'] as $name => $condition) {
                $this->assertNotEmpty(CanitoCheckExpression::canonical($condition), $name);
                if (str_ends_with($name, 'estado_valido') || str_ends_with($name, 'tipo_valido')) {
                    $this->assertStringStartsWith('BINARY ', $condition);
                }
            }
            foreach ($table['columns'] as $column) {
                $this->assertArrayHasKey('default', $column);
                $this->assertNull($column['default']);
            }
        }
        $this->assertSame(['tables' => 28, 'fk' => 42, 'unique' => 25, 'check' => 118], $counts);
        $this->assertSame(
            CanitoCheckExpression::canonical('CASE WHEN es_unidad_base = 1 THEN id_producto ELSE NULL END'),
            CanitoCheckExpression::canonical('case when (es_unidad_base=1) then id_producto else NULL end'),
        );
    }

    public function test_unknown_sql_is_rejected_instead_of_partially_compared(): void
    {
        $this->expectException(RuntimeException::class);
        CanitoCheckExpression::canonical('a = 1; DROP TABLE x');
    }

    #[TestWith([null, true])]
    #[TestWith(['NULL', true])]
    #[TestWith(['0', false])]
    #[TestWith(["'NULL'", false])]
    #[TestWith(['current_timestamp()', false])]
    public function test_unapproved_defaults_are_rejected(mixed $default, bool $valid): void
    {
        $column = (object) ['type' => 'tinyint(1)', 'nullable' => 'NO', 'extra' => '', 'default_value' => $default];
        if (! $valid) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('DEFAULT no aprobado');
        }
        (new ReflectionMethod(CanitoSchemaAdequacy::class, 'assertColumn'))->invoke(
            null, 'producto', 'requiere_vencimiento', $column,
            CanitoSchemaAdequacy::definition()['tables']['producto']['columns']['requiere_vencimiento'],
        );
        if ($valid) {
            $this->addToAssertionCount(1);
        }
    }

    #[TestWith([['a', 'b'], true])]
    #[TestWith([['b', 'a'], false])]
    #[TestWith([['a'], false])]
    #[TestWith([[], false])]
    public function test_primary_key_columns_and_order_are_verified(array $columns, bool $valid): void
    {
        $rows = array_map(static fn (string $column): object => (object) [
            'name' => 'PRIMARY', 'col' => $column, 'non_unique' => 0, 'prefix_length' => null,
        ], $columns);
        DB::shouldReceive('select')->once()->andReturn($rows);
        if (! $valid) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Clave primaria');
        }
        (new ReflectionMethod(CanitoSchemaAdequacy::class, 'assertPrimaryKey'))->invoke(null, 'ejemplo', ['a', 'b']);
        if ($valid) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_previous_stage_must_have_its_real_nullable_columns(): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        Schema::shouldReceive('hasTable')->andReturnUsing(static fn (string $table): bool => isset($definition['tables'][$table]));
        DB::shouldReceive('statement')->never();
        DB::shouldReceive('select')->andReturnUsing(static function (string $sql, array $bindings = []) use ($definition): array {
            if (str_contains($sql, 'KEY_COLUMN_USAGE')) {
                $rows = [];
                foreach ($definition['tables'] as $table => $specification) {
                    foreach ($specification['foreign_keys'] as $name => $key) {
                        foreach ($key['columns'] as $position => $column) {
                            $rows[] = (object) ['source_table' => $table, 'name' => $name, 'source_column' => $column,
                                'target_table' => $key['table'], 'target_column' => $key['references'][$position],
                                'delete_rule' => 'RESTRICT', 'update_rule' => 'RESTRICT'];
                        }
                    }
                }

                return $rows;
            }
            if (str_contains($sql, 'information_schema.COLUMNS')) {
                $rows = [];
                foreach ($definition['tables'][$bindings[0]]['columns'] as $name => $column) {
                    $types = ['q' => 'bigint(20) unsigned', 's' => 'varchar(255)', 'd' => 'date', 'm' => 'decimal(18,4)'];
                    $rows[] = (object) ['name' => $name, 'type' => $types[$column['type']], 'nullable' => 'NO',
                        'collation' => 'utf8mb4_unicode_ci', 'extra' => $column['auto'] ? 'auto_increment' : '',
                        'expression' => null, 'default_value' => null];
                }

                return $rows;
            }
            throw new LogicException('Consulta inesperada en prueba.');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empleado.paterno');
        CanitoSchemaAdequacy::verifyCompletedStages(2);
    }

    public function test_prerequisites_cover_each_completed_stage(): void
    {
        $methods = ['verifySalesNames', 'verifyCatalogColumns', 'verifyOperationColumns', 'verifyAddedColumns',
            'verifyStates', 'verifyUniqueIndexes', 'verifyForeignKeys', 'verifyChecks'];
        for ($position = 0; $position < 9; $position++) {
            $this->assertSame(array_slice($methods, 0, $position), array_column(CanitoSchemaAdequacy::prerequisiteChecks($position), 'method'));
        }
        foreach ([9 => 25, 10 => 26, 11 => 27] as $position => $tables) {
            $this->assertSame([['method' => 'verifyFinalSchema', 'arguments' => [$tables]]], CanitoSchemaAdequacy::prerequisiteChecks($position));
        }
    }

    #[TestWith(['2026-11-09T10:20:30Z'])]
    #[TestWith(['2026-11-09T10:20:30-04:00'])]
    #[TestWith(['2024-02-29T10:20:30.123456+00:00'])]
    #[TestWith(['2026-11-16T18:03:51.1-04:00'])]
    #[TestWith(['2026-11-16T18:03:51.496220+05:45'])]
    #[TestWith(['2026-11-16T18:03:51.000000+14:00'])]
    public function test_iso_timestamps_with_explicit_timezone_are_accepted(string $timestamp): void
    {
        $this->assertInstanceOf(\DateTimeImmutable::class, CanitoSchemaAdequacy::parseBackupTimestamp($timestamp));
    }

    #[TestWith(['now'])]
    #[TestWith(['yesterday'])]
    #[TestWith(['2026-02-30T10:20:30Z'])]
    #[TestWith(['2026-11-09T10:20:30'])]
    #[TestWith(['2026-11-09T25:20:30Z'])]
    #[TestWith(['2026-11-09T10:20:60Z'])]
    #[TestWith(['2026-11-09T10:20:30+14:30'])]
    #[TestWith(['2026-11-09T10:20:30+15:00'])]
    #[TestWith(['2026-11-16T18:03:51.4962208-04:00'])]
    #[TestWith([null])]
    #[TestWith([[]])]
    public function test_relative_invalid_and_unzoned_dates_are_rejected(mixed $timestamp): void
    {
        $this->expectException(RuntimeException::class);
        CanitoSchemaAdequacy::parseBackupTimestamp($timestamp);
    }

    public function test_login_collision_audit_uses_the_model_normalizer_and_returns_only_ids(): void
    {
        $this->assertSame(
            ['collisions' => [[1, 2], [3, 4]], 'noncanonical_ids' => [1, 3]],
            User::auditLogins([
                ['id_usuario' => 1, 'login' => "\t ADMIN \r\n"],
                (object) ['id_usuario' => 2, 'login' => 'admin'],
                ['id_usuario' => 3, 'login' => 'ÁNGEL'],
                ['id_usuario' => 4, 'login' => 'ángel'],
            ]),
        );
    }

    public function test_process_exclusion_cannot_be_reentered_and_is_released_after_exception(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'canito_mutex_');
        try {
            try {
                CanitoExecutionFence::exclusive(static function () use ($path): void {
                    CanitoExecutionFence::exclusive(static fn () => null, $path);
                }, $path);
                $this->fail('Se permitió un segundo ejecutor.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('otro ejecutor', $exception->getMessage());
            }
            $this->assertSame(7, CanitoExecutionFence::exclusive(static fn (): int => 7, $path));
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private function isolatedServer(): array
    {
        return [
            'server' => (object) ['account' => 'canito_maintenance@localhost', 'active_role' => null, 'connection_id' => 42,
                'read_only' => 1, 'event_scheduler' => 'OFF', 'skip_grants' => 0, 'session_limit' => 1],
            'accounts' => [
                (object) ['username' => 'canito_maintenance', 'host' => 'localhost', 'is_role' => 'N', 'connection_limit' => 1, 'unlimited' => 0, 'locked' => null],
                (object) ['username' => 'root', 'host' => 'localhost', 'is_role' => 'N', 'connection_limit' => 0, 'unlimited' => 1, 'locked' => 'true'],
            ],
            'privileges' => [(object) ['privilege' => 'PROCESS', 'grantable' => 'NO'], (object) ['privilege' => 'READ ONLY ADMIN', 'grantable' => 'NO'],
                (object) ['privilege' => 'REPLICA MONITOR', 'grantable' => 'NO']],
            'roles' => 0, 'sessions' => [], 'transactions' => 0, 'xa' => [], 'replicas' => [], 'wsrep' => [], 'routines' => 0,
        ];
    }

    /** @param array<string, mixed> $state */
    private function connectionFor(array &$state, ?\Closure &$hook = null): Connection
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldNotReceive('statement');
        $connection->shouldNotReceive('affectingStatement');
        $connection->shouldReceive('selectOne')->andReturnUsing(static function (string $sql) use (&$state): object {
            if (str_contains($sql, 'CURRENT_USER()')) {
                return $state['server'];
            }
            $key = str_contains($sql, 'roles_mapping') ? 'roles' : (str_contains($sql, 'INNODB_TRX') ? 'transactions' : 'routines');

            return (object) ['n' => $state[$key]];
        });
        $connection->shouldReceive('select')->andReturnUsing(static function (string $sql) use (&$state): array {
            foreach (['global_priv' => 'accounts', 'USER_PRIVILEGES' => 'privileges', 'PROCESSLIST' => 'sessions',
                'XA RECOVER' => 'xa', 'SLAVES STATUS' => 'replicas', 'GLOBAL_VARIABLES' => 'wsrep'] as $needle => $key) {
                if (str_contains($sql, $needle)) {
                    return $state[$key];
                }
            }
            throw new LogicException('Consulta no prevista.');
        });
        $connection->shouldReceive('beforeExecuting')->andReturnUsing(static function (\Closure $callback) use (&$hook, $connection): Connection {
            $hook = $callback;

            return $connection;
        });

        return $connection;
    }

    public function test_only_a_fenced_server_is_accepted(): void
    {
        $state = $this->isolatedServer();
        $this->assertSame(42, CanitoExecutionFence::assertIsolation($this->connectionFor($state)));
    }

    #[TestWith(['readonly'])]
    #[TestWith(['events'])]
    #[TestWith(['skip_grants'])]
    #[TestWith(['unlimited_executor'])]
    #[TestWith(['unlocked_external'])]
    #[TestWith(['external_session'])]
    #[TestWith(['transaction'])]
    #[TestWith(['xa'])]
    #[TestWith(['replica'])]
    #[TestWith(['galera'])]
    #[TestWith(['trigger'])]
    #[TestWith(['missing_process'])]
    #[TestWith(['missing_monitor'])]
    #[TestWith(['grant_option'])]
    #[TestWith(['role'])]
    #[TestWith(['unlimited_public_role'])]
    public function test_external_writers_or_bypasses_prevent_execution(string $problem): void
    {
        $state = $this->isolatedServer();
        switch ($problem) {
            case 'readonly': $state['server']->read_only = 0;
                break;
            case 'events': $state['server']->event_scheduler = 'ON';
                break;
            case 'skip_grants': $state['server']->skip_grants = 1;
                break;
            case 'unlimited_executor': $state['accounts'][0]->unlimited = 1;
                break;
            case 'unlocked_external': $state['accounts'][1]->locked = null;
                break;
            case 'external_session': $state['sessions'] = [(object) ['id' => 100]];
                break;
            case 'transaction': $state['transactions'] = 1;
                break;
            case 'xa': $state['xa'] = [(object) ['data' => 'prepared']];
                break;
            case 'replica': $state['replicas'] = [(object) ['Slave_SQL_Running' => 'Yes', 'Slave_IO_Running' => 'No']];
                break;
            case 'galera': $state['wsrep'] = [(object) ['value' => 'ON']];
                break;
            case 'trigger': $state['routines'] = 1;
                break;
            case 'missing_process': array_shift($state['privileges']);
                break;
            case 'missing_monitor': array_pop($state['privileges']);
                break;
            case 'grant_option': $state['privileges'][0]->grantable = 'YES';
                break;
            case 'role': $state['roles'] = 1;
                break;
            case 'unlimited_public_role':
                $state['accounts'][] = (object) ['is_role' => 'Y', 'unlimited' => 1];
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoExecutionFence::assertIsolation($this->connectionFor($state));
    }

    public function test_the_write_hook_rechecks_isolation_before_allowing_an_operation(): void
    {
        $state = $this->isolatedServer();
        $hook = null;
        $connection = $this->connectionFor($state, $hook);
        $release = CanitoExecutionFence::protectWrites($connection, 42);
        try {
            $hook('ALTER TABLE simulated_only', [], $connection);
            $state['sessions'] = [(object) ['id' => 100]];
            try {
                $hook('UPDATE simulated_only', [], $connection);
                $this->fail('No se detectó la pérdida de aislamiento.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('sesiones externas', $exception->getMessage());
            }
        } finally {
            $release();
        }
        $this->addToAssertionCount(1);
    }

    public function test_a_changed_connection_identity_stops_the_write_hook(): void
    {
        $state = $this->isolatedServer();
        $hook = null;
        $connection = $this->connectionFor($state, $hook);
        $release = CanitoExecutionFence::protectWrites($connection, 42);
        $state['server']->connection_id = 43;
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cambió la conexión');
            $hook('ALTER TABLE simulated_only', [], $connection);
        } finally {
            $release();
        }
    }
}
