<?php

namespace Tests\Feature;

use App\Support\CanitoExecutionFence;
use App\Support\CanitoRehearsal;
use App\Support\CanitoSchemaAdequacy;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use Monolog\Handler\NullHandler;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class CanitoRehearsalTest extends TestCase
{
    private string|false $originalMode;

    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalMode = getenv('CANITO_EXECUTION_MODE');
        $this->originalStorage = $this->app->storagePath();
        putenv('CANITO_EXECUTION_MODE=REHEARSAL');
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('PDO real prohibido en pruebas de ensayo.'),
                'canito_offline', '', ['driver' => 'mysql', 'name' => $name],
            ));
        }
        $this->app->useStoragePath(CanitoRehearsal::ROOT.'/laravel-storage');
    }

    protected function tearDown(): void
    {
        putenv($this->originalMode === false ? 'CANITO_EXECUTION_MODE' : 'CANITO_EXECUTION_MODE='.$this->originalMode);
        $this->app->useStoragePath($this->originalStorage);
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> */
    private function connections(): array
    {
        return [CanitoRehearsal::CONNECTION => [
            'driver' => 'mysql', 'host' => CanitoRehearsal::HOST, 'port' => CanitoRehearsal::PORT,
            'database' => CanitoRehearsal::DATABASE, 'username' => CanitoRehearsal::USERNAME,
            'password' => 'synthetic-offline-secret', 'url' => null, 'unix_socket' => '',
            'prefix' => '', 'strict' => true, 'options' => [],
        ]];
    }

    private function server(): object
    {
        return (object) [
            'db' => CanitoRehearsal::DATABASE, 'account' => 'canito_ensayo@127.0.0.1',
            'hostname' => 'CANITO-OFFLINE', 'port' => 3316, 'server_id' => 3316,
            'datadir' => 'D:\\canito_mariadb_ensayo\\data\\', 'bind_address' => '127.0.0.1',
            'skip_name_resolve' => 1, 'version' => '10.11.16-MariaDB',
            'basedir' => CanitoRehearsal::RUNTIME, 'pid_file' => CanitoRehearsal::ROOT.'/run/canito.pid',
            'tmpdir' => CanitoRehearsal::ROOT.'/tmp', 'log_error' => CanitoRehearsal::ROOT.'/logs/canito.err',
            'plugin_dir' => CanitoRehearsal::RUNTIME.'/lib/plugin',
            'named_pipe' => 'OFF', 'skip_networking' => 'OFF',
        ];
    }

    public function test_only_the_pinned_configuration_is_accepted_without_opening_pdo(): void
    {
        CanitoRehearsal::assertConfiguration($this->connections(), CanitoRehearsal::CONNECTION);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['driver', 'mariadb'])]
    #[TestWith(['host', 'localhost'])]
    #[TestWith(['port', 3306])]
    #[TestWith(['port', '3316invalid'])]
    #[TestWith(['database', 'farmacia'])]
    #[TestWith(['username', 'root'])]
    #[TestWith(['password', ''])]
    #[TestWith(['url', 'mysql://root@127.0.0.1:3306/farmacia'])]
    #[TestWith(['unix_socket', 'MySQL'])]
    #[TestWith(['strict', false])]
    #[TestWith(['read', ['host' => '127.0.0.1', 'port' => 3306]])]
    #[TestWith(['write', null])]
    #[TestWith(['direct', ['database' => 'farmacia']])]
    #[TestWith(['options', [1002 => 'USE farmacia']])]
    public function test_connection_bypasses_are_rejected(string $key, mixed $value): void
    {
        $connections = $this->connections();
        $connections[CanitoRehearsal::CONNECTION][$key] = $value;
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertConfiguration($connections, CanitoRehearsal::CONNECTION);
    }

    public function test_even_an_unused_alternative_connection_is_rejected(): void
    {
        $connections = $this->connections();
        $connections['mysql'] = ['database' => 'farmacia'];
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertConfiguration($connections, CanitoRehearsal::CONNECTION);
    }

    public function test_a_different_default_connection_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertConfiguration($this->connections(), 'mysql');
    }

    #[TestWith([''])]
    #[TestWith(['PRODUCTION'])]
    #[TestWith(['rehearsal'])]
    #[TestWith(['REHEARSAL '])]
    public function test_the_rehearsal_requires_the_exact_explicit_mode(string $mode): void
    {
        putenv('CANITO_EXECUTION_MODE='.$mode);
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertConfiguration($this->connections(), CanitoRehearsal::CONNECTION);
    }

    public function test_configuration_removes_original_connections_before_pdo_and_keeps_env_unchanged(): void
    {
        $hash = hash_file('sha256', base_path('.env'));
        CanitoRehearsal::configure($this->app, 'synthetic-offline-secret');
        $this->assertSame([CanitoRehearsal::CONNECTION], array_keys(config('database.connections')));
        $this->assertSame(CanitoRehearsal::DATABASE, config('database.connections.'.CanitoRehearsal::CONNECTION.'.database'));
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('file', config('app.maintenance.driver'));
        $this->assertSame('canito_null', config('logging.default'));
        $this->assertSame(NullHandler::class, config('logging.channels.canito_null.handler'));
        $this->assertSame($hash, hash_file('sha256', base_path('.env')));
        $this->assertSame([], DB::getConnections());
    }

    public function test_primary_application_storage_cannot_be_used_for_maintenance(): void
    {
        $this->app->useStoragePath($this->originalStorage);
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::configure($this->app, 'synthetic-offline-secret');
    }

    public function test_an_already_open_connection_prevents_reconfiguration(): void
    {
        DB::connection();
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::configure($this->app, 'synthetic-offline-secret');
    }

    public function test_the_independent_server_identity_is_accepted(): void
    {
        CanitoRehearsal::assertServerIdentity($this->server(), 'canito-offline');
        $this->addToAssertionCount(1);
    }

    #[TestWith(['db', 'farmacia'])]
    #[TestWith(['account', 'root@localhost'])]
    #[TestWith(['account', 'canito_ensayo@localhost'])]
    #[TestWith(['hostname', 'OTHER-HOST'])]
    #[TestWith(['port', 3306])]
    #[TestWith(['server_id', 1])]
    #[TestWith(['datadir', 'D:/xampp/mysql/data/'])]
    #[TestWith(['datadir', 'D:/canito_mariadb_ensayo/data/../data'])]
    #[TestWith(['bind_address', '0.0.0.0'])]
    #[TestWith(['skip_name_resolve', 0])]
    #[TestWith(['version', '10.11.15-MariaDB'])]
    #[TestWith(['version', '8.0.40'])]
    #[TestWith(['basedir', 'D:/xampp/mysql'])]
    #[TestWith(['pid_file', 'D:/xampp/mysql/data/mysql.pid'])]
    #[TestWith(['tmpdir', 'D:/xampp/tmp'])]
    #[TestWith(['log_error', ''])]
    #[TestWith(['plugin_dir', 'D:/xampp/mysql/lib/plugin'])]
    #[TestWith(['named_pipe', 'ON'])]
    #[TestWith(['shared_memory', 'ON'])]
    #[TestWith(['skip_networking', 'ON'])]
    public function test_real_server_mismatches_are_rejected(string $key, mixed $value): void
    {
        $server = $this->server();
        $server->{$key} = $value;
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertServerIdentity($server, 'CANITO-OFFLINE');
    }

    public function test_an_unsafe_configuration_is_rejected_before_asking_the_server(): void
    {
        $connections = $this->connections();
        $connections[CanitoRehearsal::CONNECTION]['port'] = 3306;
        config(['database.default' => CanitoRehearsal::CONNECTION, 'database.connections' => $connections]);
        $connection = Mockery::mock(Connection::class);
        $connection->shouldNotReceive('selectOne');
        $connection->shouldNotReceive('getPdo');
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertServer($connection);
    }

    #[TestWith([0])]
    #[TestWith([13])]
    public function test_unapproved_stages_stop_before_database_access(int $stage): void
    {
        DB::shouldReceive('connection')->never();
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::executeStage($stage);
    }

    public function test_verified_restore_on_port_3306_is_not_evidence_for_the_independent_server(): void
    {
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertEvidence([
            'restored_database' => CanitoRehearsal::DATABASE,
            'restored_server' => ['host' => '127.0.0.1', 'port' => 3306, 'server_id' => 1, 'datadir' => 'D:/xampp/mysql/data'],
        ]);
    }

    public function test_evidence_must_identify_the_exact_restore_destination(): void
    {
        CanitoRehearsal::assertEvidence([
            'restored_database' => CanitoRehearsal::DATABASE,
            'restored_server' => ['host' => CanitoRehearsal::HOST, 'port' => CanitoRehearsal::PORT,
                'server_id' => CanitoRehearsal::SERVER_ID, 'datadir' => CanitoRehearsal::DATADIR],
        ]);
        $this->addToAssertionCount(1);
    }

    public function test_write_guard_checks_target_again_and_can_be_released(): void
    {
        $hook = null;
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('beforeExecuting')->once()->andReturnUsing(static function (Closure $callback) use (&$hook, $connection): Connection {
            $hook = $callback;

            return $connection;
        });
        $connection->shouldNotReceive('selectOne');
        $release = CanitoRehearsal::protectTarget($connection);
        $connections = $this->connections();
        $connections[CanitoRehearsal::CONNECTION]['database'] = 'farmacia';
        config(['database.default' => CanitoRehearsal::CONNECTION, 'database.connections' => $connections]);
        try {
            $hook('ALTER TABLE offline_only', [], $connection);
            $this->fail('No se bloqueó el cambio de destino.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('database', $exception->getMessage());
        } finally {
            $release();
        }
        $hook('ALTER TABLE offline_only', [], $connection);
        $this->addToAssertionCount(1);
    }

    public function test_instance_configuration_uses_independent_paths_and_no_includes(): void
    {
        $file = database_path('canito-rehearsal.ini');
        $configuration = parse_ini_file($file, true, INI_SCANNER_RAW)['mariadbd'];
        $this->assertSame((string) CanitoRehearsal::PORT, $configuration['port']);
        $this->assertSame(CanitoRehearsal::DATADIR, $configuration['datadir']);
        $this->assertSame(CanitoRehearsal::HOST, $configuration['bind-address']);
        $this->assertSame('1', $configuration['read-only']);
        foreach (['pid-file', 'log-error', 'tmpdir', 'secure-file-priv'] as $key) {
            $this->assertStringStartsWith(CanitoRehearsal::ROOT.'/', $configuration[$key]);
        }
        $this->assertStringNotContainsString('!include', file_get_contents($file));
    }

    public function test_cached_configuration_is_rejected_before_reconfiguration(): void
    {
        $this->app->instance('config_loaded_from_cache', true);
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::configure($this->app, 'synthetic-offline-secret');
    }

    /** @return list<object> */
    private function metadataGrants(): array
    {
        $grants = [];
        foreach (CanitoRehearsal::METADATA_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $grants[] = (object) ['schema_name' => 'mysql', 'table_name' => $table, 'column_name' => $column, 'privilege' => 'SELECT', 'grantable' => 'NO'];
            }
        }

        return $grants;
    }

    /** @return list<object> */
    private function schemaGrants(): array
    {
        return array_map(static fn (string $privilege): object => (object) ['schema_name' => CanitoRehearsal::DATABASE, 'privilege' => $privilege, 'grantable' => 'NO'], CanitoRehearsal::SCHEMA_PRIVILEGES);
    }

    /** @return list<object> */
    private function viewGrants(): array
    {
        return array_map(static fn (string $view): object => (object) [
            'schema_name' => 'mysql', 'table_name' => $view, 'privilege' => 'SELECT', 'grantable' => 'NO',
        ], CanitoRehearsal::METADATA_VIEWS);
    }

    public function test_literal_schema_scope_and_read_only_metadata_grants_are_accepted(): void
    {
        CanitoRehearsal::assertGrantScope(
            [(object) ['schema_name' => str_replace('_', '\\_', CanitoRehearsal::DATABASE)]],
            $this->viewGrants(), [(object) ['privilege' => 'READ ONLY ADMIN', 'grantable' => 'NO']], $this->metadataGrants(), $this->schemaGrants(),
        );
        $this->addToAssertionCount(1);
    }

    public function test_mariadb_monitor_privilege_alias_is_accepted(): void
    {
        CanitoRehearsal::assertGrantScope(
            [(object) ['schema_name' => str_replace('_', '\\_', CanitoRehearsal::DATABASE)]], $this->viewGrants(),
            [(object) ['privilege' => 'SLAVE MONITOR', 'grantable' => 'NO']], $this->metadataGrants(), $this->schemaGrants(),
        );
        $this->addToAssertionCount(1);
    }

    public function test_evidence_template_does_not_claim_an_unperformed_restore(): void
    {
        $evidence = json_decode(file_get_contents(database_path('canito-rehearsal-evidence.example.json')), true, flags: JSON_THROW_ON_ERROR);
        CanitoRehearsal::assertEvidence($evidence);
        $this->assertFalse($evidence['restore_verified']);
        $this->assertFalse($evidence['writers_stopped']);
        $this->assertSame('', $evidence['verified_at']);
        $this->assertSame('', $evidence['restore_report_sha256']);
    }

    public function test_each_stage_requires_exactly_the_baseline_and_preceding_stages(): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        foreach (range(1, 12) as $number) {
            $ran = array_merge($definition['baseline_migrations'], array_slice($definition['stages'], 0, $number - 1));
            CanitoRehearsal::assertStageHistory($number, array_reverse($ran));
            $this->addToAssertionCount(1);
        }
    }

    #[TestWith(['missing'])]
    #[TestWith(['future'])]
    #[TestWith(['duplicate'])]
    public function test_changed_history_stops_before_artisan_can_prepare_a_repository(string $problem): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        $ran = $definition['baseline_migrations'];
        if ($problem === 'missing') {
            array_pop($ran);
        } elseif ($problem === 'future') {
            $ran[] = $definition['stages'][0];
        } else {
            $ran[0] = $ran[1];
        }
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertStageHistory(1, $ran);
    }

    #[TestWith(['wildcard'])]
    #[TestWith(['original'])]
    #[TestWith(['additional_schema'])]
    #[TestWith(['metadata_write'])]
    #[TestWith(['super'])]
    #[TestWith(['connection_admin'])]
    #[TestWith(['create_user'])]
    #[TestWith(['grant_option'])]
    #[TestWith(['column_privilege'])]
    #[TestWith(['full_table_select'])]
    #[TestWith(['index'])]
    #[TestWith(['references'])]
    #[TestWith(['delete'])]
    public function test_broader_privileges_are_rejected(string $problem): void
    {
        $schemas = [(object) ['schema_name' => str_replace('_', '\\_', CanitoRehearsal::DATABASE)]];
        $tables = $this->viewGrants();
        $globals = [];
        $columns = $this->metadataGrants();
        $schemaPrivileges = $this->schemaGrants();
        switch ($problem) {
            case 'wildcard': $schemas[0]->schema_name = CanitoRehearsal::DATABASE;
                break;
            case 'original': $schemas[0]->schema_name = 'farmacia';
                break;
            case 'additional_schema': $schemas[] = (object) ['schema_name' => 'other'];
                break;
            case 'metadata_write': $tables[] = (object) ['schema_name' => 'mysql', 'table_name' => 'db', 'privilege' => 'UPDATE', 'grantable' => 'NO'];
                break;
            case 'column_privilege': $columns[0]->privilege = 'UPDATE';
                break;
            case 'full_table_select': $tables[] = (object) ['schema_name' => 'mysql', 'table_name' => 'global_priv', 'privilege' => 'SELECT', 'grantable' => 'NO'];
                break;
            case 'index':
            case 'references':
            case 'delete': $schemaPrivileges[] = (object) ['schema_name' => CanitoRehearsal::DATABASE, 'privilege' => strtoupper($problem), 'grantable' => 'NO'];
                break;
            default: $globals[] = (object) ['privilege' => $problem === 'grant_option' ? 'PROCESS' : strtoupper(str_replace('_', ' ', $problem)), 'grantable' => $problem === 'grant_option' ? 'YES' : 'NO'];
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertGrantScope($schemas, $tables, $globals, $columns, $schemaPrivileges);
    }

    /** @return array{list<object>, list<object>} */
    private function accountMetadata(): array
    {
        $accounts = [];
        foreach ([['canito_ensayo', '127.0.0.1', 'N', 'false', '1'],
            ['canito_fence_owner', 'localhost', 'N', 'true', '0'], ['PUBLIC', '', 'Y', 'true', '0'],
            ['root', '127.0.0.1', 'N', 'true', '0']] as [$name, $host, $role, $locked, $limit]) {
            $accounts[] = (object) ['username' => $name, 'host' => $host, 'is_role' => $role, 'locked' => $locked,
                'global_access' => '0', 'unlimited' => 0, 'connection_limit' => $limit];
        }
        $grants = [];
        foreach (['canito_fence_owner' => CanitoRehearsal::OWNER_COLUMNS, 'canito_ensayo' => CanitoRehearsal::METADATA_COLUMNS] as $user => $tables) {
            foreach ($tables as $table => $columns) {
                foreach ($columns as $column) {
                    $grants[] = (object) ['username' => $user, 'host' => $user === 'canito_ensayo' ? '127.0.0.1' : 'localhost',
                        'scope' => 'COLUMN', 'schema_name' => 'mysql', 'table_name' => $table, 'column_name' => $column,
                        'privilege' => 'Select', 'grantable' => 'N'];
                }
            }
        }
        foreach ($this->viewGrants() as $view) {
            $grants[] = (object) ['username' => 'canito_ensayo', 'host' => '127.0.0.1', 'scope' => 'TABLE',
                'schema_name' => 'mysql', 'table_name' => $view->table_name, 'column_name' => '', 'privilege' => 'Select', 'grantable' => 'N'];
        }
        foreach (CanitoRehearsal::SCHEMA_PRIVILEGES as $privilege) {
            $grants[] = (object) ['username' => 'canito_ensayo', 'host' => '127.0.0.1', 'scope' => 'SCHEMA',
                'schema_name' => str_replace('_', '\\_', CanitoRehearsal::DATABASE), 'table_name' => '', 'column_name' => '',
                'privilege' => $privilege, 'grantable' => 'N'];
        }

        return [$accounts, $grants];
    }

    public function test_all_accounts_are_audited_without_authentication_material(): void
    {
        [$accounts, $grants] = $this->accountMetadata();
        CanitoRehearsal::assertAccountMetadata($accounts, $grants);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['public_schema'])]
    #[TestWith(['public_global'])]
    #[TestWith(['other_role'])]
    #[TestWith(['role_mapping'])]
    #[TestWith(['proxy'])]
    #[TestWith(['owner_unlocked'])]
    #[TestWith(['owner_global'])]
    #[TestWith(['owner_extra_column'])]
    #[TestWith(['raw_priv_executor'])]
    #[TestWith(['additional_database'])]
    #[TestWith(['external_unlocked'])]
    #[TestWith(['missing_owner'])]
    #[TestWith(['missing_public'])]
    #[TestWith(['missing_metadata'])]
    #[TestWith(['duplicate_account'])]
    public function test_effective_permission_escalations_and_incomplete_metadata_stop_the_fence(string $problem): void
    {
        [$accounts, $grants] = $this->accountMetadata();
        $extra = clone $grants[array_key_last($grants)];
        switch ($problem) {
            case 'public_schema': $extra->username = 'PUBLIC';
                $extra->host = '';
                break;
            case 'public_global': $accounts[2]->global_access = '1';
                break;
            case 'other_role':
                $role = clone $accounts[2];
                $role->username = 'unexpected_role';
                $accounts[] = $role;
                $extra->username = 'unexpected_role';
                $extra->host = '';
                break;
            case 'role_mapping': $extra->scope = 'ROLE';
                break;
            case 'proxy': $extra->scope = 'PROXY';
                break;
            case 'owner_unlocked': $accounts[1]->locked = 'false';
                break;
            case 'owner_global': $accounts[1]->global_access = '1';
                break;
            case 'owner_extra_column':
                $extra = clone $grants[0];
                $extra->column_name = 'authentication_string';
                break;
            case 'raw_priv_executor':
                $extra = clone $grants[0];
                $extra->username = 'canito_ensayo';
                $extra->host = '127.0.0.1';
                break;
            case 'additional_database': $extra->schema_name = 'farmacia';
                break;
            case 'external_unlocked': $accounts[3]->locked = 'false';
                break;
            case 'missing_owner': unset($accounts[1]);
                break;
            case 'missing_public': unset($accounts[2]);
                break;
            case 'missing_metadata': unset($accounts[1]->global_access);
                break;
            case 'duplicate_account': $accounts[] = clone $accounts[1];
                break;
        }
        $grants[] = $extra;
        $this->expectException(RuntimeException::class);
        CanitoRehearsal::assertAccountMetadata(array_values($accounts), $grants);
    }

    public function test_rehearsal_fence_uses_safe_views_and_still_rejects_public(): void
    {
        [$accounts, $grants] = $this->accountMetadata();
        $grants[] = (object) ['username' => 'PUBLIC', 'host' => '', 'scope' => 'SCHEMA'];
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('selectOne')->once()->andReturn((object) [
            'account' => 'canito_ensayo@127.0.0.1', 'active_role' => null, 'connection_id' => 42,
            'read_only' => 1, 'event_scheduler' => 'OFF', 'skip_grants' => 0, 'session_limit' => 1,
        ]);
        $connection->shouldReceive('select')->with('SELECT * FROM mysql.canito_fence_accounts')->once()->andReturn($accounts);
        $connection->shouldReceive('select')->with('SELECT * FROM mysql.canito_fence_grants')->once()->andReturn($grants);
        $connection->shouldNotReceive('statement');
        $this->expectException(RuntimeException::class);
        CanitoExecutionFence::assertIsolation($connection);
    }

    public function test_rehearsal_write_fence_accepts_only_the_safe_profile_and_rechecks_public(): void
    {
        [$accounts, $grants] = $this->accountMetadata();
        $hook = null;
        $connection = Mockery::mock(Connection::class);
        $connection->shouldNotReceive('statement');
        $connection->shouldReceive('selectOne')->andReturnUsing(static function (string $sql): object {
            if (str_contains($sql, 'CURRENT_USER()')) {
                return (object) ['account' => 'canito_ensayo@127.0.0.1', 'active_role' => null, 'connection_id' => 42,
                    'read_only' => 1, 'event_scheduler' => 'OFF', 'skip_grants' => 0, 'session_limit' => 1];
            }

            return (object) ['n' => 0];
        });
        $connection->shouldReceive('select')->andReturnUsing(static function (string $sql) use ($accounts, &$grants): array {
            if ($sql === 'SELECT * FROM mysql.canito_fence_accounts') {
                return $accounts;
            }
            if ($sql === 'SELECT * FROM mysql.canito_fence_grants') {
                return $grants;
            }
            if (str_contains($sql, 'USER_PRIVILEGES')) {
                return array_map(static fn (string $name): object => (object) ['privilege' => $name, 'grantable' => 'NO'],
                    ['PROCESS', 'READ ONLY ADMIN', 'REPLICA MONITOR']);
            }
            if ($sql === 'XA RECOVER' || $sql === 'SHOW ALL SLAVES STATUS'
                || str_contains($sql, 'PROCESSLIST') || str_contains($sql, 'GLOBAL_VARIABLES')) {
                return [];
            }
            throw new LogicException('El ensayo intentó consultar metadatos fuera de las vistas seguras.');
        });
        $connection->shouldReceive('beforeExecuting')->once()->andReturnUsing(static function (Closure $callback) use (&$hook, $connection): Connection {
            $hook = $callback;

            return $connection;
        });
        $this->assertSame(42, CanitoExecutionFence::assertIsolation($connection));
        $release = CanitoExecutionFence::protectWrites($connection, 42);
        $hook('ALTER TABLE offline_probe', [], $connection);
        $grants[] = (object) ['username' => 'PUBLIC', 'host' => '', 'scope' => 'SCHEMA'];
        try {
            $this->expectException(RuntimeException::class);
            $hook('ALTER TABLE offline_probe', [], $connection);
        } finally {
            $release();
        }
    }

    public function test_password_parameters_are_marked_sensitive_for_exception_traces(): void
    {
        foreach (['passwordFromInput' => 0, 'configure' => 1] as $method => $index) {
            $parameter = (new \ReflectionMethod(CanitoRehearsal::class, $method))->getParameters()[$index];
            $this->assertCount(1, $parameter->getAttributes(\SensitiveParameter::class));
        }
    }

    public function test_view_owner_has_only_select_columns_and_the_executor_has_no_priv_access(): void
    {
        $sql = file_get_contents(database_path('canito-rehearsal-metadata.sql'));
        $this->assertStringContainsString('REVOKE ALL PRIVILEGES, GRANT OPTION FROM PUBLIC;', $sql);
        $this->assertStringContainsString("CREATE USER 'canito_fence_owner'@'localhost' ACCOUNT LOCK;", $sql);
        $this->assertSame(2, substr_count($sql, "DEFINER='canito_fence_owner'@'localhost' SQL SECURITY DEFINER VIEW"));
        foreach (CanitoRehearsal::OWNER_COLUMNS as $table => $columns) {
            preg_match('/GRANT SELECT \\(([^)]+)\\) ON mysql\\.'.$table.' TO /', $sql, $matches);
            $this->assertSame($columns, array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', $matches[1])));
        }
        $grants = file_get_contents(database_path('canito-rehearsal-grants.sql'));
        $this->assertStringNotContainsString('global_priv', $grants);
        $this->assertStringNotContainsString('mysql.user', $grants);
    }

    public function test_credentials_arrive_through_json_input_without_changing_environment(): void
    {
        $secret = "quote\" slash\\ newline\n#secret";
        $environment = getenv('CANITO_REHEARSAL_PASSWORD');
        $this->assertSame($secret, CanitoRehearsal::passwordFromInput(json_encode(['username' => CanitoRehearsal::USERNAME, 'password' => $secret], JSON_THROW_ON_ERROR)));
        $this->assertSame($environment, getenv('CANITO_REHEARSAL_PASSWORD'));
    }

    #[TestWith(['not-json'])]
    #[TestWith(['{"username":"root","password":"synthetic-secret"}'])]
    #[TestWith(['{"username":"canito_ensayo","password":""}'])]
    #[TestWith(['{"username":"canito_ensayo","password":"secret","url":"mysql://root@127.0.0.1/farmacia"}'])]
    public function test_invalid_credentials_stop_without_exposing_the_input(string $input): void
    {
        try {
            CanitoRehearsal::passwordFromInput($input);
            $this->fail('Se aceptaron credenciales inválidas.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('synthetic-secret', $exception->getMessage());
        }
    }
}
