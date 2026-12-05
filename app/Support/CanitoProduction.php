<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\NullHandler;
use PDO;
use RuntimeException;

/** Scoped production protocol. The global laboratory fence remains unchanged. */
final class CanitoProduction
{
    public const CONNECTION = 'canito_production';

    public const ROOT = 'D:/respaldos_canito/produccion';

    public const IDENTITY_SQL = 'SELECT DATABASE() AS db, VERSION() AS version, @@port AS port, @@server_id AS server_id, @@datadir AS datadir, @@basedir AS basedir, @@pid_file AS pid_file, CURRENT_USER() AS account, CONNECTION_ID() AS connection_id, @@global.read_only AS read_only';

    private const APPROVED_PROFILE_BOOTSTRAP_SHA256 = '7da3679830193bf073dcf0ce654d380598f8185803c3931e802835009fcf8052';

    private const APPROVED_PROFILE_HOOK_SHA256 = '0e8d685675eddae57b1753bce27096d6aab0bc8b77e0eabd128798dfbe4d56ca';

    private static ?Closure $fence = null;

    private static ?string $stageName = null;

    public static function enabled(): bool
    {
        return getenv('CANITO_EXECUTION_MODE') === 'PRODUCTION';
    }

    /** @return array<string, mixed> */
    public static function connection(#[\SensitiveParameter] string $password): array
    {
        if ($password === '') {
            throw new RuntimeException('Falta contraseña privada del ejecutor.');
        }

        return [
            'driver' => 'mysql', 'url' => null, 'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'farmacia', 'username' => 'canito_adecuacion', 'password' => $password,
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null,
            'options' => [PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::ATTR_TIMEOUT => 5],
        ];
    }

    public static function configure(Application $app, #[\SensitiveParameter] string $password): void
    {
        if (! self::enabled() || $app->configurationIsCached()
            || ($app->resolved('db') && $app->make('db')->getConnections() !== [])) {
            throw new RuntimeException('Se requiere modo explícito, sin caché ni conexiones previas.');
        }
        $app->make('config')->set([
            'database.default' => self::CONNECTION,
            'database.connections' => [self::CONNECTION => self::connection($password)],
            'app.debug' => false, 'logging.default' => 'canito_null',
            'logging.channels.canito_null' => ['driver' => 'monolog', 'handler' => NullHandler::class],
            'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync',
        ]);
    }

    public static function assertConfiguration(array $connections, string $default): void
    {
        $actual = $connections[self::CONNECTION] ?? [];
        if ($default !== self::CONNECTION || array_keys($connections) !== [self::CONNECTION]
            || ! is_string($actual['password'] ?? null) || $actual['password'] === ''
            || $actual !== self::connection($actual['password'])) {
            throw new RuntimeException('Conexión alternativa o configuración no fijada a farmacia/3306.');
        }
    }

    public static function path(string $path): string
    {
        return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
    }

    public static function assertIdentity(array $identity, bool $worker = true): void
    {
        if (($identity['db'] ?? null) !== 'farmacia' || (string) ($identity['port'] ?? '') !== '3306'
            || (string) ($identity['server_id'] ?? '') !== '1'
            || ($identity['version'] ?? null) !== '10.11.16-MariaDB'
            || self::path($identity['datadir'] ?? '') !== 'd:/xampp/mysql/data'
            || self::path($identity['basedir'] ?? '') !== 'd:/xampp/mysql'
            || ($worker && ($identity['account'] ?? null) !== 'canito_adecuacion@127.0.0.1')
            || (! $worker && ($identity['account'] ?? null) !== 'root@localhost')) {
            throw new RuntimeException('Identidad distinta de producción aprobada.');
        }
    }

    public static function assertPhp(): void
    {
        foreach (['display_errors', 'display_startup_errors', 'log_errors', 'html_errors'] as $setting) {
            if (filter_var(ini_get($setting), FILTER_VALIDATE_BOOLEAN)) {
                throw new RuntimeException('Ajustes PHP no privados.');
            }
        }
        if (! filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOLEAN) || getenv('MYSQL_PWD')) {
            throw new RuntimeException('Argumentos de excepciones o credenciales de entorno no permitidos.');
        }
    }

    /** @return array<string, mixed> */
    public static function checkedJson(string $file, string $sha256): array
    {
        if (! is_file($file) || ! preg_match('/^[a-f0-9]{64}$/iD', $sha256)
            || ! hash_equals(strtolower($sha256), (string) hash_file('sha256', $file))) {
            throw new RuntimeException('Evidencia ausente o SHA-256 distinto.');
        }
        $data = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Evidencia no estructurada.');
        }

        return $data;
    }

    /** This is checked repeatedly; flags alone never authorize writes. */
    public static function assertOperations(array $proof, array $identity): void
    {
        $checked = CanitoSchemaAdequacy::parseBackupTimestamp($proof['checked_at'] ?? null);
        if (abs(time() - $checked->getTimestamp()) > 60 || ($proof['stage_authorized'] ?? null) !== self::$stageName
            || ($proof['writers_stopped'] ?? false) !== true || ($proof['recovery_access_verified'] ?? false) !== true
            || ($proof['profile_activated'] ?? false) !== true || ($proof['http_status'] ?? null) !== 503
            || ($proof['http_marker'] ?? null) !== 'farmacia'
            || self::path($proof['executable'] ?? '') !== 'd:/xampp/mysql/bin/mysqld.exe'
            || ! is_file($identity['pid_file'])
            || (int) file_get_contents($identity['pid_file']) !== ($proof['pid'] ?? null)
            || ! app()->isDownForMaintenance()) {
            throw new RuntimeException('Falta cierre HTTP, escritores detenidos, identidad de proceso o recuperación reciente.');
        }
        foreach (['bootstrap', 'http_gate', 'profile', 'protected_manifest', 'writer_inventory'] as $kind) {
            $file = $proof[$kind.'_file'] ?? '';
            $hash = $proof[$kind.'_sha256'] ?? '';
            if (! is_file($file) || ! hash_equals($hash, (string) hash_file('sha256', $file))) {
                throw new RuntimeException('Cambió una pieza de la barrera operativa.');
            }
        }
        if (realpath($proof['bootstrap_file']) !== realpath(base_path('bootstrap/app.php'))
            || realpath($proof['http_gate_file']) !== realpath(public_path('.htaccess'))
            || realpath($proof['profile_file']) !== realpath(CanitoProductionApplicationProfile::FILE)
            || ! is_file(database_path('canito_production_bootstrap_hook.php'))) {
            throw new RuntimeException('Perfil o cierre HTTP no instalados en la aplicación real.');
        }
        self::assertApprovedProfileHookSources(
            (string) file_get_contents($proof['bootstrap_file']),
            (string) file_get_contents(database_path('canito_production_bootstrap_hook.php')),
        );
        $profile = json_decode((string) file_get_contents($proof['profile_file']), true, 4, JSON_THROW_ON_ERROR);
        CanitoProductionApplicationProfile::connection($profile);
        self::assertProtectedFiles(self::checkedJson($proof['protected_manifest_file'], $proof['protected_manifest_sha256']));
    }

    /** Accept only the reviewed bootstrap and hook; comments or alternative callbacks cannot substitute them. */
    public static function assertApprovedProfileHookSources(string $bootstrap, string $hook): void
    {
        if (! hash_equals(self::APPROVED_PROFILE_BOOTSTRAP_SHA256, hash('sha256', $bootstrap))
            || ! hash_equals(self::APPROVED_PROFILE_HOOK_SHA256, hash('sha256', $hook))) {
            throw new RuntimeException('El bootstrap o hook del perfil difiere del mecanismo aprobado.');
        }
    }

    public static function assertProtectedFiles(array $files): void
    {
        $paths = [];
        foreach ($files as $file) {
            if (! is_file($file['Path']) || ! hash_equals(strtolower($file['Hash']), (string) hash_file('sha256', $file['Path']))) {
                throw new RuntimeException('Cambió un archivo protegido.');
            }
            $paths[] = self::path($file['Path']);
        }
        $required = array_merge(glob(database_path('migrations/*.php')), [base_path('.env'), app_path('Support/CanitoExecutionFence.php')]);
        foreach ($required as $file) {
            if (! in_array(self::path($file), $paths, true)) {
                throw new RuntimeException('El manifiesto no cubre todos los archivos protegidos.');
            }
        }
    }

    public static function assertBundle(): void
    {
        $bundle = json_decode((string) file_get_contents(database_path('canito_production_bundle.sha256.json')), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($bundle['prepared_files'] ?? null) || count($bundle['prepared_files']) < 10) {
            throw new RuntimeException('Paquete aprobado ausente o incompleto.');
        }
        foreach ($bundle['prepared_files'] as $file) {
            if (! str_starts_with(self::path($file['Path']), self::path(base_path()).'/')
                || ! is_file($file['Path']) || ! hash_equals(strtolower($file['Hash']), (string) hash_file('sha256', $file['Path']))) {
                throw new RuntimeException('Cambió un auxiliar del paquete aprobado.');
            }
        }
        self::assertProtectedFiles(json_decode((string) file_get_contents(database_path('canito_production_protected.sha256.json')), true, 16, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function snapshot(Connection $connection, string $database = 'farmacia'): array
    {
        if ($database !== 'farmacia' && ! preg_match('/^farmacia_recuperacion_\d{8}_\d{6}$/D', $database)) {
            throw new RuntimeException('Base de instantánea no autorizada.');
        }
        $tables = $connection->select('SELECT TABLE_NAME AS name, AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'BASE TABLE\' ORDER BY TABLE_NAME', [$database]);
        $defaults = (array) $connection->selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$database]);
        if (! isset($defaults['charset'], $defaults['collation'])) {
            throw new RuntimeException('No se pudieron comprobar los valores predeterminados de la base.');
        }
        $result = ['database_defaults' => $defaults, 'tables' => [], 'states' => [], 'history' => []];
        foreach ($tables as $entry) {
            $table = $entry->name;
            if (! preg_match('/^[a-z_-]+$/D', $table)) {
                throw new RuntimeException('Nombre de tabla inesperado.');
            }
            $name = str_replace(['detalle-venta', 'detalle_venta-lote'], ['detalle_venta', 'detalle_venta_lote'], $table);
            if (isset($result['tables'][$name])) {
                throw new RuntimeException('Dos nombres físicos ocupan la misma tabla conceptual.');
            }
            $pk = $connection->select("SELECT COLUMN_NAME AS name FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION", [$database, $table]);
            if ($pk === []) {
                throw new RuntimeException('Tabla sin clave primaria.');
            }
            $order = implode(',', array_map(static fn (object $key): string => '`'.$key->name.'`', $pk));
            $rows = $connection->select('SELECT * FROM `'.$table.'` ORDER BY '.$order);
            if ($table === 'migrations') {
                $result['history'] = array_map(static fn (object $row): array => (array) $row, $rows);
            }
            $context = hash_init('sha256');
            foreach ($rows as $row) {
                $values = (array) $row;
                if (in_array($table, ['empleado', 'rol', 'usuario'], true)) {
                    $result['states'][$table][] = $values['estado'];
                    unset($values['estado']);
                }
                ksort($values, SORT_STRING);
                hash_update($context, serialize($values));
            }
            $ddl = (array) $connection->selectOne('SHOW CREATE TABLE `'.$table.'`');
            $result['tables'][$name] = [
                'physical_name' => $table,
                'count' => count($rows), 'next_id' => $entry->next_id, 'data_sha256' => hash_final($context),
                'ddl_exact' => preg_replace('/ AUTO_INCREMENT=\d+/', '', array_values($ddl)[1]),
                'ddl' => preg_replace('/ AUTO_INCREMENT=\d+/', '', str_replace(['`detalle-venta`', '`detalle_venta-lote`'], ['`detalle_venta`', '`detalle_venta_lote`'], array_values($ddl)[1])),
            ];
        }
        ksort($result['tables'], SORT_STRING);
        $result['constraints'] = [];
        foreach ($connection->select('SELECT CONSTRAINT_TYPE AS kind, COUNT(*) AS total FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? GROUP BY CONSTRAINT_TYPE', [$database]) as $count) {
            $result['constraints'][$count->kind] = (int) $count->total;
        }
        ksort($result['constraints'], SORT_STRING);

        return $result;
    }

    public static function assertHistory(array $history, int $completed): void
    {
        $definition = CanitoSchemaAdequacy::definition();
        $actual = array_column($history, 'migration');
        $expected = array_merge($definition['baseline_migrations'], array_slice($definition['stages'], 0, $completed));
        if ($actual !== $expected) {
            throw new RuntimeException('Historial fuera de orden, duplicado o etapa ya aplicada.');
        }
    }

    public static function assertPreserved(array $before, array $after, int $stage): void
    {
        if ($before['database_defaults'] !== $after['database_defaults']) {
            throw new RuntimeException('Cambió el juego de caracteres o collation predeterminado de farmacia.');
        }
        foreach ($before['tables'] as $name => $table) {
            $expectedName = $stage === 1 ? $name : $table['physical_name'];
            if (($after['tables'][$name]['physical_name'] ?? null) !== $expectedName) {
                throw new RuntimeException('Nombre físico diferente del autorizado: '.$name);
            }
            if ($name !== 'migrations' && ($after['tables'][$name]['data_sha256'] ?? null) !== $table['data_sha256']) {
                throw new RuntimeException('Cambió un dato existente: '.$name);
            }
            if ($name !== 'migrations' && ($after['tables'][$name]['next_id'] ?? null) !== $table['next_id']) {
                throw new RuntimeException('Cambió un contador AUTO_INCREMENT existente: '.$name);
            }
            if (! isset(CanitoSchemaAdequacy::definition()['tables'][$name]) && ($after['tables'][$name]['ddl'] ?? null) !== $table['ddl']) {
                throw new RuntimeException('Cambió una tabla auxiliar protegida: '.$name);
            }
        }
        $expectedStates = $before['states'];
        if ($stage === 5) {
            foreach ($expectedStates as &$values) {
                $values = array_map(static fn (string $state): string => $state === 'Activo' ? 'ACTIVO' : $state, $values);
            }
            unset($values);
        }
        if ($after['states'] !== $expectedStates || array_slice($after['history'], 0, count($before['history'])) !== $before['history']) {
            throw new RuntimeException('Estados o historial previo alterados.');
        }
        foreach (array_diff_key($after['tables'], $before['tables']) as $table) {
            if ($table['count'] !== 0) {
                throw new RuntimeException('Una tabla nueva no está vacía.');
            }
        }
        self::assertHistory($after['history'], $stage);
        $counts = [
            1 => [34, 28, 4, 0], 2 => [34, 28, 4, 0], 3 => [34, 28, 4, 0], 4 => [34, 28, 4, 0],
            5 => [34, 28, 4, 0], 6 => [34, 28, 21, 0], 7 => [34, 32, 21, 0], 8 => [34, 32, 21, 109],
            9 => [34, 32, 21, 109], 10 => [35, 34, 22, 110], 11 => [36, 39, 26, 116], 12 => [37, 42, 27, 118],
        ][$stage];
        $actual = [count($after['tables']), $after['constraints']['FOREIGN KEY'] ?? 0, $after['constraints']['UNIQUE'] ?? 0, $after['constraints']['CHECK'] ?? 0];
        if ($actual !== $counts || ($after['constraints']['PRIMARY KEY'] ?? 0) !== $counts[0]) {
            throw new RuntimeException('Totales físicos distintos de la etapa validada.');
        }
    }

    /** Reject all administrative/cross-schema statements; source files are pinned separately. */
    public static function assertWrite(string $sql, array $bindings, int $stage): void
    {
        if (str_contains($sql, ';') || preg_match('~--|/\*|#~', $sql)) {
            throw new RuntimeException('SQL múltiple o comentario no aprobado.');
        }
        $withoutStrings = preg_replace("/'(?:''|\\\\.|[^'\\\\])*'/s", "''", $sql);
        if ($withoutStrings === null || preg_match('/[`a-z0-9_]\s*\./i', $withoutStrings)) {
            throw new RuntimeException('SQL cualificado o literal no reconocido.');
        }
        $definition = CanitoSchemaAdequacy::definition();
        $allowed = array_merge(array_keys($definition['tables']), ['detalle-venta', 'detalle_venta-lote']);
        if (preg_match('/^\\s*(?:alter table|create table)\\s+`([^`]+)`/i', $sql, $match)) {
            if (! in_array($match[1], $allowed, true)) {
                throw new RuntimeException('Tabla DDL fuera del diseño.');
            }

            return;
        }
        if (preg_match('/^\\s*rename table /i', $sql)) {
            if ($stage !== 1 || trim($sql) !== 'RENAME TABLE `detalle-venta` TO `detalle_venta`, `detalle_venta-lote` TO `detalle_venta_lote`') {
                throw new RuntimeException('Renombrado fuera de la primera etapa.');
            }

            return;
        }
        if (preg_match('/^update `(empleado|rol|usuario)` set `estado` = \\? where BINARY `estado` = \\?$/iD', $sql)
            && $stage === 5 && $bindings === ['ACTIVO', 'Activo']) {
            return;
        }
        if (preg_match('/^insert into `migrations` \\(`migration`, `batch`\\) values \\(\\?, \\?\\)$/iD', $sql)
            && ($bindings[0] ?? null) === $definition['stages'][$stage - 1] && is_int($bindings[1] ?? null)) {
            return;
        }
        throw new RuntimeException('Escritura no prevista por el protocolo de producción.');
    }

    public static function run(string $migrationFile, Closure $operation, Closure $verification): void
    {
        if (! self::enabled() || self::$fence === null || pathinfo($migrationFile, PATHINFO_FILENAME) !== self::$stageName) {
            throw new RuntimeException('No se permite DDL de producción fuera del ejecutor exclusivo.');
        }
        (self::$fence)();
        $operation();
        $verification();
        (self::$fence)();
    }

    /** Executes one explicit stage only; no retries, rollback or automatic repair. */
    public static function executeStage(int $stage, CanitoProductionObserver $observer, array $proof, string $evidenceFile): array
    {
        if ($stage < 1 || $stage > 12 || self::$fence !== null || ! self::enabled()) {
            throw new RuntimeException('Etapa o contexto no autorizado.');
        }
        self::assertBundle();
        self::assertConfiguration(config('database.connections'), config('database.default'));
        $connection = DB::connection();
        $connection->setReconnector(static function (): never {
            throw new RuntimeException('Reconexión o reintento prohibidos tras un fallo.');
        });
        $connection->setReadPdo($connection->getPdo());
        $identity = (array) $connection->selectOne(self::IDENTITY_SQL);
        self::assertIdentity($identity);
        self::$stageName = CanitoSchemaAdequacy::definition()['stages'][$stage - 1];
        $lock = fopen(self::ROOT.'/ejecutor.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Otro ejecutor posee el bloqueo local.');
        }
        $sqlLock = false;
        $guardActive = false;
        $completed = false;
        try {
            $sqlLock = (int) $connection->selectOne("SELECT GET_LOCK('canito:production:farmacia', 0) AS acquired")->acquired === 1;
            if (! $sqlLock) {
                throw new RuntimeException('Otro ejecutor posee el bloqueo SQL.');
            }
            $evidence = CanitoSchemaAdequacy::verifyBackupEvidence($evidenceFile, 'farmacia');
            $restoration = self::checkedJson($evidence['restore_report_file'], $evidence['restore_report_sha256']);
            if (($restoration['backup_sha256'] ?? null) !== $evidence['backup_sha256']
                || ($restoration['source_snapshot_sha256'] ?? null) !== ($evidence['snapshot_sha256'] ?? null)
                || ($restoration['all_columns_equal'] ?? false) !== true || ($restoration['all_structure_equal'] ?? false) !== true
                || ($restoration['check_table_ok'] ?? false) !== true
                || ($restoration['restored_database'] ?? null) !== $evidence['restored_database']
                || ($restoration['restored_port'] ?? 3306) === 3306) {
                throw new RuntimeException('Restauración independiente no acreditada.');
            }
            self::$fence = static function () use ($observer, $proof, $identity, $connection): void {
                self::assertConfiguration(config('database.connections'), config('database.default'));
                if (array_diff(array_keys(DB::getConnections()), [self::CONNECTION]) !== []) {
                    throw new RuntimeException('Existe una conexión Laravel alternativa.');
                }
                $current = (array) $connection->selectOne(self::IDENTITY_SQL);
                self::assertIdentity($current);
                if ($current['connection_id'] !== $identity['connection_id']) {
                    throw new RuntimeException('Cambió la sesión del ejecutor.');
                }
                self::assertOperations($proof, $current);
                CanitoProductionObserver::assertIsolation($observer->inspect(), (int) $current['connection_id']);
            };
            (self::$fence)();
            $before = self::snapshot($connection);
            self::assertHistory($before['history'], $stage - 1);
            $backupSnapshot = self::checkedJson($evidence['snapshot_file'], $evidence['snapshot_sha256']);
            if ($before !== $backupSnapshot) {
                throw new RuntimeException('El estado actual difiere del respaldo restaurado y verificado.');
            }
            if (CanitoSchemaAdequacy::protectedFingerprints() !== $evidence['protected_rows_sha256']) {
                throw new RuntimeException('Los datos protegidos difieren del respaldo.');
            }
            CanitoSchemaAdequacy::verifyProductionState($stage - 1);
            $guardActive = true;
            $connection->beforeExecuting(static function (string $sql, array $bindings) use (&$guardActive, $stage): void {
                if (! $guardActive || preg_match('/^\\s*(?:select|show)\\b/i', $sql)) {
                    return;
                }
                self::assertWrite($sql, $bindings, $stage);
                (self::$fence)();
            });
            $migration = require database_path('migrations/'.self::$stageName.'.php');
            $migration->up();
            CanitoSchemaAdequacy::verifyProductionState($stage);
            $batch = (int) DB::table('migrations')->max('batch') + 1;
            DB::table('migrations')->insert(['migration' => self::$stageName, 'batch' => $batch]);
            $after = self::snapshot($connection);
            self::assertPreserved($before, $after, $stage);
            (self::$fence)();
            $completed = true;

            return ['status' => 'OK', 'stage' => $stage, 'migration' => self::$stageName,
                'tables' => count($after['tables']), 'history' => count($after['history']),
                'constraints' => $after['constraints'], 'snapshot' => $after];
        } finally {
            $guardActive = false;
            self::$fence = null;
            self::$stageName = null;
            if ($sqlLock && $completed) {
                $connection->selectOne("SELECT RELEASE_LOCK('canito:production:farmacia')");
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
