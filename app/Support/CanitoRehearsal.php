<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\NullHandler;
use RuntimeException;

/** Infrastructure for the isolated rehearsal; never a domain model. */
final class CanitoRehearsal
{
    public const CONNECTION = 'canito_rehearsal';

    public const DATABASE = 'farmacia_verificacion_20261109_164129';

    public const HOST = '127.0.0.1';

    public const PORT = 3316;

    public const USERNAME = 'canito_ensayo';

    public const ROOT = 'D:/canito_mariadb_ensayo';

    public const DATADIR = self::ROOT.'/data';

    public const RUNTIME = self::ROOT.'/runtime';

    public const SERVER_ID = 3316;

    public const SCHEMA_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'CREATE', 'ALTER', 'DROP'];

    public const METADATA_COLUMNS = [
        'db' => ['user', 'host', 'db'],
        'roles_mapping' => ['user', 'host'],
    ];

    public const METADATA_VIEWS = ['canito_fence_accounts', 'canito_fence_grants'];

    public const OWNER_COLUMNS = [
        'global_priv' => ['user', 'host', 'priv'],
        'user' => ['user', 'host', 'is_role', 'max_user_connections'],
        'db' => ['user', 'host', 'db', 'select_priv', 'insert_priv', 'update_priv', 'delete_priv', 'create_priv', 'drop_priv', 'grant_priv', 'references_priv', 'index_priv', 'alter_priv', 'create_tmp_table_priv', 'lock_tables_priv', 'create_view_priv', 'show_view_priv', 'create_routine_priv', 'alter_routine_priv', 'execute_priv', 'event_priv', 'trigger_priv', 'delete_history_priv'],
        'tables_priv' => ['user', 'host', 'db', 'table_name', 'table_priv'],
        'columns_priv' => ['user', 'host', 'db', 'table_name', 'column_name', 'column_priv'],
        'procs_priv' => ['user', 'host', 'db', 'routine_name', 'proc_priv'],
        'roles_mapping' => ['user', 'host', 'role', 'admin_option'],
        'proxies_priv' => ['user', 'host', 'proxied_user', 'proxied_host', 'with_grant'],
    ];

    public static function passwordFromInput(#[\SensitiveParameter] string $input): string
    {
        try {
            $credential = json_decode($input, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Credenciales de entrada inválidas.');
        }
        if (! is_array($credential) || array_diff(array_keys($credential), ['username', 'password']) !== []
            || ($credential['username'] ?? null) !== self::USERNAME
            || ! is_string($credential['password'] ?? null) || $credential['password'] === ''
            || strlen($credential['password']) > 4096 || str_contains($credential['password'], "\0")) {
            throw new RuntimeException('Credenciales de ensayo rechazadas.');
        }

        return $credential['password'];
    }

    public static function enabled(): bool
    {
        $mode = getenv('CANITO_EXECUTION_MODE');
        if ($mode === false || $mode === '' || $mode === 'PRODUCTION') {
            return false;
        }
        if ($mode !== 'REHEARSAL') {
            throw new RuntimeException('Modo de adecuación desconocido; no se abrirá ninguna conexión.');
        }

        return true;
    }

    public static function configure(Application $app, #[\SensitiveParameter] string $password): void
    {
        if (! self::enabled() || $password === '' || $app->configurationIsCached()
            || self::normalizePath($app->storagePath()) !== self::normalizePath(self::ROOT.'/laravel-storage')
            || ($app->resolved('db') && $app->make('db')->getConnections() !== [])) {
            throw new RuntimeException('El ensayo exige modo explícito, contraseña, almacenamiento separado y configuración sin conexiones previas ni caché.');
        }

        $app->make('config')->set([
            'database.default' => self::CONNECTION,
            'database.connections' => [self::CONNECTION => [
                'driver' => 'mysql', 'url' => null, 'host' => self::HOST, 'port' => self::PORT,
                'database' => self::DATABASE, 'username' => self::USERNAME, 'password' => $password,
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null, 'options' => [],
            ]],
            'app.debug' => false,
            'app.maintenance.driver' => 'file',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
            'logging.default' => 'canito_null',
            'logging.channels.canito_null' => ['driver' => 'monolog', 'handler' => NullHandler::class],
        ]);
        self::assertConfiguration(config('database.connections'), config('database.default'));
    }

    /** @param array<string, array<string, mixed>> $connections */
    public static function assertConfiguration(array $connections, string $default): void
    {
        if (! self::enabled() || $default !== self::CONNECTION || array_keys($connections) !== [self::CONNECTION]) {
            throw new RuntimeException('El ensayo solo admite una conexión, sin alternativas hacia farmacia.');
        }
        $config = $connections[self::CONNECTION];
        foreach (['driver' => 'mysql', 'host' => self::HOST, 'database' => self::DATABASE,
            'username' => self::USERNAME, 'unix_socket' => '', 'prefix' => '', 'strict' => true] as $key => $expected) {
            if (($config[$key] ?? null) !== $expected) {
                throw new RuntimeException("Configuración de ensayo rechazada: {$key}.");
            }
        }
        if (! in_array($config['port'] ?? null, [self::PORT, (string) self::PORT], true)
            || ! is_string($config['password'] ?? null) || $config['password'] === ''
            || ! in_array($config['url'] ?? null, [null, ''], true) || ($config['options'] ?? []) !== []
            || array_intersect(['read', 'write', 'direct', 'pool', 'connector'], array_keys($config)) !== []) {
            throw new RuntimeException('Puerto, credenciales, URL u opciones alternativas de ensayo rechazados.');
        }
    }

    public static function assertConfiguredTarget(): void
    {
        self::assertConfiguration(config('database.connections'), config('database.default'));
        if (self::normalizePath(storage_path()) !== self::normalizePath(self::ROOT.'/laravel-storage')) {
            throw new RuntimeException('El mantenimiento del ensayo debe usar almacenamiento Laravel independiente.');
        }
        foreach (DB::getConnections() as $name => $connection) {
            if ($name !== self::CONNECTION || $connection->getDatabaseName() !== self::DATABASE) {
                throw new RuntimeException('Existe una conexión abierta fuera del ensayo autorizado.');
            }
        }
    }

    public static function normalizePath(string $path): string
    {
        return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
    }

    public static function assertServerIdentity(object $server, string $hostname): void
    {
        foreach (['basedir' => self::RUNTIME, 'pid_file' => self::ROOT.'/run/canito.pid',
            'tmpdir' => self::ROOT.'/tmp', 'log_error' => self::ROOT.'/logs/canito.err',
            'plugin_dir' => self::RUNTIME.'/lib/plugin'] as $field => $expected) {
            if (self::normalizePath((string) ($server->{$field} ?? '')) !== self::normalizePath($expected)) {
                throw new RuntimeException('Rutas del servidor fuera de la instancia independiente.');
            }
        }
        foreach (['named_pipe', 'skip_networking'] as $field) {
            if (! in_array($server->{$field} ?? null, [0, '0', 'OFF', false], true)) {
                throw new RuntimeException('El ensayo requiere exclusivamente TCP IPv4 local.');
            }
        }
        if (property_exists($server, 'shared_memory')
            && ! in_array($server->shared_memory, [0, '0', 'OFF', false], true)) {
            throw new RuntimeException('No se admite memoria compartida si el servidor expone esa capacidad.');
        }
        if (($server->db ?? null) !== self::DATABASE || ($server->account ?? null) !== self::USERNAME.'@'.self::HOST
            || (int) ($server->port ?? 0) !== self::PORT || (int) ($server->server_id ?? 0) !== self::SERVER_ID
            || self::normalizePath((string) ($server->datadir ?? '')) !== self::normalizePath(self::DATADIR)
            || strcasecmp((string) ($server->hostname ?? ''), $hostname) !== 0
            || ($server->bind_address ?? null) !== self::HOST || (int) ($server->skip_name_resolve ?? 0) !== 1
            || ! preg_match('/^10\.11\.16-MariaDB(?:[-+].*)?$/D', (string) ($server->version ?? ''))) {
            throw new RuntimeException('La identidad real del servidor de ensayo no coincide; operación detenida.');
        }
    }

    public static function assertServer(Connection $connection): void
    {
        self::assertConfiguredTarget();
        if ($connection->getName() !== self::CONNECTION || $connection->getDriverName() !== 'mysql'
            || $connection->getDatabaseName() !== self::DATABASE) {
            throw new RuntimeException('Conexión real ajena al ensayo.');
        }
        $server = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, '
            .'@@hostname AS hostname, @@port AS port, @@datadir AS datadir, @@server_id AS server_id, '
            .'@@bind_address AS bind_address, @@skip_name_resolve AS skip_name_resolve, @@basedir AS basedir, '
            .'@@pid_file AS pid_file, @@tmpdir AS tmpdir, @@log_error AS log_error, @@plugin_dir AS plugin_dir, VERSION() AS version');
        foreach ($connection->select("SELECT VARIABLE_NAME AS name, VARIABLE_VALUE AS value FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME IN ('NAMED_PIPE','SHARED_MEMORY','SKIP_NETWORKING')") as $variable) {
            $server->{strtolower($variable->name)} = $variable->value;
        }
        self::assertServerIdentity($server, (string) gethostname());
        $realDirectory = realpath(self::DATADIR);
        if ($realDirectory === false || self::normalizePath($realDirectory) !== self::normalizePath(self::DATADIR)) {
            throw new RuntimeException('El directorio de ensayo falta o redirige a otra ubicación.');
        }
        $grantee = "'".self::USERNAME."'@'".self::HOST."'";
        self::assertGrantScope(
            $connection->select('SELECT Db AS schema_name FROM mysql.db WHERE User=? AND Host=?', [self::USERNAME, self::HOST]),
            $connection->select('SELECT TABLE_SCHEMA AS schema_name, TABLE_NAME AS table_name, PRIVILEGE_TYPE AS privilege, IS_GRANTABLE AS grantable FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE=?', [$grantee]),
            $connection->select('SELECT PRIVILEGE_TYPE AS privilege, IS_GRANTABLE AS grantable FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=?', [$grantee]),
            $connection->select('SELECT TABLE_SCHEMA AS schema_name, TABLE_NAME AS table_name, COLUMN_NAME AS column_name, PRIVILEGE_TYPE AS privilege, IS_GRANTABLE AS grantable FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE=?', [$grantee]),
            $connection->select('SELECT TABLE_SCHEMA AS schema_name, PRIVILEGE_TYPE AS privilege, IS_GRANTABLE AS grantable FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE=?', [$grantee]),
        );
        self::assertAccountMetadata(
            $connection->select('SELECT * FROM mysql.canito_fence_accounts'),
            $connection->select('SELECT * FROM mysql.canito_fence_grants'),
        );
    }

    /** @param list<object> $schemas
     * @param  list<object>  $tables
     * @param  list<object>  $globals
     * @param  list<object>  $columns
     * @param  list<object>  $schemaPrivileges
     */
    public static function assertGrantScope(array $schemas, array $tables, array $globals, array $columns, array $schemaPrivileges): void
    {
        $exactPattern = str_replace('_', '\\_', self::DATABASE);
        if (count($schemas) !== 1 || ($schemas[0]->schema_name ?? null) !== $exactPattern) {
            throw new RuntimeException('Los permisos deben limitarse al nombre literal de la base de ensayo, sin comodines ni permisos adicionales.');
        }
        $actualViews = [];
        foreach ($tables as $table) {
            if ($table->schema_name !== 'mysql' || ! in_array($table->table_name, self::METADATA_VIEWS, true)
                || $table->privilege !== 'SELECT' || $table->grantable !== 'NO') {
                throw new RuntimeException('Solo se permite leer las dos vistas seguras de metadatos.');
            }
            $actualViews[] = $table->table_name;
        }
        sort($actualViews, SORT_STRING);
        if ($actualViews !== self::METADATA_VIEWS) {
            throw new RuntimeException('Faltan las vistas seguras de metadatos.');
        }
        $actualColumns = [];
        foreach ($columns as $column) {
            $table = strtolower($column->table_name);
            $name = strtolower($column->column_name);
            if ($column->schema_name !== 'mysql' || ! in_array($name, self::METADATA_COLUMNS[$table] ?? [], true)
                || $column->privilege !== 'SELECT' || $column->grantable !== 'NO') {
                throw new RuntimeException('Solo se permite SELECT sobre las columnas de metadatos indispensables.');
            }
            $actualColumns[] = $table.'.'.$name;
        }
        $expectedColumns = [];
        foreach (self::METADATA_COLUMNS as $table => $names) {
            foreach ($names as $name) {
                $expectedColumns[] = $table.'.'.$name;
            }
        }
        sort($actualColumns, SORT_STRING);
        sort($expectedColumns, SORT_STRING);
        if ($actualColumns !== $expectedColumns) {
            throw new RuntimeException('Los permisos de columnas no coinciden con los metadatos auditados.');
        }
        $actualPrivileges = [];
        foreach ($schemaPrivileges as $privilege) {
            if (! in_array($privilege->schema_name, [self::DATABASE, $exactPattern], true)
                || ! in_array($privilege->privilege, self::SCHEMA_PRIVILEGES, true) || $privilege->grantable !== 'NO') {
                throw new RuntimeException('Privilegios de esquema no aprobados para el ensayo.');
            }
            $actualPrivileges[] = $privilege->privilege;
        }
        $expectedPrivileges = self::SCHEMA_PRIVILEGES;
        sort($actualPrivileges, SORT_STRING);
        sort($expectedPrivileges, SORT_STRING);
        if ($actualPrivileges !== $expectedPrivileges) {
            throw new RuntimeException('Faltan permisos indispensables de la base de ensayo.');
        }
        foreach ($globals as $privilege) {
            if (! in_array(str_replace(' ', '_', strtoupper($privilege->privilege)), ['USAGE', 'PROCESS', 'READ_ONLY_ADMIN', 'REPLICA_MONITOR', 'SLAVE_MONITOR'], true)
                || $privilege->grantable !== 'NO') {
                throw new RuntimeException('Privilegios globales no aprobados para la cuenta de ensayo.');
            }
        }
    }

    /**
     * Check all accounts, implicit PUBLIC, roles, proxies and the locked view owner.
     *
     * @param  list<object>  $accounts
     * @param  list<object>  $grants
     */
    public static function assertAccountMetadata(array $accounts, array $grants): void
    {
        $byAccount = [];
        $profiles = [];
        foreach ($accounts as $account) {
            foreach (['username', 'host', 'is_role', 'connection_limit', 'locked', 'global_access', 'unlimited'] as $field) {
                if (! property_exists($account, $field)) {
                    throw new RuntimeException('Metadatos de cuentas incompletos.');
                }
            }
            $key = $account->username.'@'.$account->host;
            if (isset($byAccount[$key]) || ! in_array($account->is_role, ['Y', 'N'], true)
                || ! preg_match('/^\\d+$/D', (string) $account->global_access)) {
                throw new RuntimeException('Metadatos de cuentas ambiguos.');
            }
            $byAccount[$key] = $account;
            $profiles[$key] = [];
            if ($account->is_role === 'Y') {
                if ((string) $account->global_access !== '0' || (int) $account->unlimited !== 0) {
                    throw new RuntimeException('PUBLIC y los demás roles deben carecer de privilegios.');
                }
            } elseif ($key !== self::USERNAME.'@'.self::HOST
                && ! in_array((string) $account->locked, ['true', '1'], true)) {
                throw new RuntimeException('Todas las cuentas externas deben estar bloqueadas.');
            }
        }
        foreach ($grants as $grant) {
            $key = $grant->username.'@'.$grant->host;
            if (! isset($byAccount[$key]) || in_array($grant->scope, ['ROLE', 'PROXY'], true)
                || $byAccount[$key]->is_role === 'Y') {
                throw new RuntimeException('Se rechazan privilegios heredados, roles y proxies.');
            }
            foreach (explode(',', $grant->privilege) as $privilege) {
                $profiles[$key][] = implode('|', [$grant->scope, $grant->schema_name, strtolower($grant->table_name),
                    strtolower($grant->column_name), strtoupper($privilege), $grant->grantable]);
            }
        }
        $owner = 'canito_fence_owner@localhost';
        if (! isset($byAccount[$owner], $byAccount[self::USERNAME.'@'.self::HOST], $byAccount['PUBLIC@'])
            || $byAccount['PUBLIC@']->is_role !== 'Y'
            || $byAccount[$owner]->is_role !== 'N' || (string) $byAccount[$owner]->global_access !== '0'
            || (int) $byAccount[$owner]->unlimited !== 0
            || ! in_array((string) $byAccount[$owner]->locked, ['true', '1'], true)) {
            throw new RuntimeException('Faltan PUBLIC, el ejecutor o el propietario bloqueado y mínimo de las vistas.');
        }
        $expectedOwner = [];
        $expectedExecutor = [];
        foreach (self::OWNER_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $expectedOwner[] = "COLUMN|mysql|{$table}|{$column}|SELECT|N";
            }
        }
        foreach (self::METADATA_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $expectedExecutor[] = "COLUMN|mysql|{$table}|{$column}|SELECT|N";
            }
        }
        foreach (self::METADATA_VIEWS as $view) {
            $expectedExecutor[] = "TABLE|mysql|{$view}||SELECT|N";
        }
        $pattern = str_replace('_', '\\_', self::DATABASE);
        foreach (self::SCHEMA_PRIVILEGES as $privilege) {
            $expectedExecutor[] = "SCHEMA|{$pattern}|||{$privilege}|N";
        }
        foreach ([$owner => $expectedOwner, self::USERNAME.'@'.self::HOST => $expectedExecutor] as $key => $expected) {
            sort($expected, SORT_STRING);
            sort($profiles[$key], SORT_STRING);
            if ($profiles[$key] !== $expected) {
                throw new RuntimeException('Los permisos efectivos no coinciden con el perfil mínimo auditado.');
            }
        }
    }

    /** Require settings supplied before PHP starts, without changing the global php.ini. */
    public static function assertSecurePhpRuntime(): void
    {
        foreach (['zend.exception_ignore_args' => '1', 'display_errors' => '0', 'display_startup_errors' => '0',
            'log_errors' => '0', 'html_errors' => '0'] as $key => $value) {
            if ((string) ini_get($key) !== $value) {
                throw new RuntimeException('Use exclusivamente el lanzador PHP endurecido.');
            }
        }
    }

    /** @param array<string, mixed> $evidence */
    public static function assertEvidence(array $evidence): void
    {
        $server = $evidence['restored_server'] ?? [];
        if (($evidence['restored_database'] ?? null) !== self::DATABASE || ! is_array($server)
            || ($server['host'] ?? null) !== self::HOST || ($server['port'] ?? null) !== self::PORT
            || ($server['server_id'] ?? null) !== self::SERVER_ID
            || self::normalizePath((string) ($server['datadir'] ?? '')) !== self::normalizePath(self::DATADIR)) {
            throw new RuntimeException('La evidencia debe verificar la restauración en la instancia independiente de ensayo.');
        }
    }

    public static function protectTarget(Connection $connection): Closure
    {
        $active = true;
        $connection->beforeExecuting(static function (string $query) use ($connection, &$active): void {
            if ($active && ! preg_match('/^\s*(?:SELECT|SHOW|XA\s+RECOVER)\b/i', $query)) {
                self::assertServer($connection);
            }
        });

        return static function () use (&$active): void {
            $active = false;
        };
    }

    public static function executeStage(int $number): int
    {
        if ($number < 1 || $number > 12) {
            throw new RuntimeException('Etapa de ensayo fuera del listado aprobado.');
        }
        self::assertConfiguredTarget();
        $evidence = CanitoSchemaAdequacy::verifyBackupEvidence((string) getenv('CANITO_BACKUP_EVIDENCE'), 'farmacia');
        self::assertEvidence($evidence);
        if (! app()->isDownForMaintenance()) {
            throw new RuntimeException('Falta mantenimiento en el almacenamiento independiente del ensayo.');
        }

        return CanitoExecutionFence::exclusive(static function () use ($number): int {
            $connection = DB::connection();
            $connection->setReconnector(static function (): never {
                throw new RuntimeException('No se permite reconectar durante el ensayo.');
            });
            self::assertServer($connection);
            $connection->setReadPdo($connection->getPdo());
            $id = CanitoExecutionFence::assertIsolation($connection);
            self::assertStageHistory($number, $connection->table('migrations')->pluck('migration')->all());
            CanitoSchemaAdequacy::verifyCompletedStages($number - 1);
            $releaseTarget = self::protectTarget($connection);
            $releaseFence = CanitoExecutionFence::protectWrites($connection, $id);
            try {
                $file = database_path('migrations/'.CanitoSchemaAdequacy::definition()['stages'][$number - 1].'.php');
                $kernel = app(Kernel::class);
                $result = $kernel->call('migrate', ['--database' => self::CONNECTION, '--path' => [$file],
                    '--realpath' => true, '--force' => true, '--no-interaction' => true]);

                return $result;
            } finally {
                $releaseFence();
                $releaseTarget();
            }
        }, storage_path('framework/canito-rehearsal-runner.lock'));
    }

    /** @param list<string> $ran */
    public static function assertStageHistory(int $number, array $ran): void
    {
        if ($number < 1 || $number > 12) {
            throw new RuntimeException('Etapa fuera del orden aprobado.');
        }
        $definition = CanitoSchemaAdequacy::definition();
        $expected = array_merge($definition['baseline_migrations'], array_slice($definition['stages'], 0, $number - 1));
        if (count($ran) !== count($expected) || array_diff($ran, $expected) !== [] || array_diff($expected, $ran) !== []) {
            throw new RuntimeException('El historial del ensayo no corresponde exactamente al inicio de esta etapa.');
        }
    }
}
