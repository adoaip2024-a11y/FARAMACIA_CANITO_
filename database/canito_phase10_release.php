<?php

use App\Models\Categoria;
use App\Models\ExistenciaPresentacion;
use App\Models\FormaFarmaceutica;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Umedida;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Support\CanitoProduction;
use App\Support\CanitoProductionApplicationProfile;
use App\Support\CanitoProductionObserver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

$phase = 'INPUT';
try {
    CanitoProduction::assertPhp();
    $mode = $argv[1] ?? '';
    if (! in_array($mode, ['--application', '--restore-approved-permissions'], true)) {
        throw new RuntimeException('Acción de activación no autorizada.');
    }
    if ($mode === '--restore-approved-permissions') {
        $input = json_decode(stream_get_contents(STDIN, 16384), true, 8, JSON_THROW_ON_ERROR);
        $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=farmacia;charset=utf8mb4', 'root', $input['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5, PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        ]);
        unset($input);
        $observer = new CanitoProductionObserver($pdo);
        $before = $observer->inspect();
        CanitoProductionObserver::assertIsolation($before, (int) $before['observer_id']);
        $backup = 'D:/respaldos_canito/produccion/mantenimiento_20261116_172109_60898732/application-grants.before.json';
        $grantBackup = CanitoProduction::checkedJson($backup, preg_split('/\s+/', trim(file_get_contents($backup.'.sha256')))[0]);
        $original = array_column($grantBackup['original_grants'], 'PRIVILEGE_TYPE');
        sort($original, SORT_STRING);
        if ($original !== ['DELETE', 'INSERT', 'SELECT', 'UPDATE']
            || $grantBackup['endpoint'] !== '127.0.0.1:3306' || $grantBackup['database'] !== 'farmacia'
            || $grantBackup['account'] !== 'canito_app_farmacia@127.0.0.1') {
            throw new RuntimeException('Permisos originales no aprobados.');
        }
        $connection = new MySqlConnection($pdo, 'farmacia', '', ['driver' => 'mysql']);
        $snapshot = CanitoProduction::snapshot($connection);
        $accountFingerprints = $pdo->query('SELECT User, Host, SHA2(Priv,256) AS fingerprint FROM mysql.global_priv ORDER BY User,Host')->fetchAll(PDO::FETCH_ASSOC);
        $phase = 'RESTORE_ORIGINAL_DML';
        $pdo->exec("GRANT INSERT, UPDATE, DELETE ON farmacia.* TO 'canito_app_farmacia'@'127.0.0.1'");
        $after = $observer->inspect();
        $grants = array_values(array_filter($after['schema_grants'], static fn (array $row): bool => $row['GRANTEE'] === "'canito_app_farmacia'@'127.0.0.1'"));
        $actual = array_column($grants, 'PRIVILEGE_TYPE');
        sort($actual, SORT_STRING);
        if ($actual !== $original || array_filter($grants, static fn (array $row): bool => $row['TABLE_SCHEMA'] !== 'farmacia' || $row['IS_GRANTABLE'] !== 'NO') !== []) {
            throw new RuntimeException('Permisos restaurados diferentes de los aprobados.');
        }
        foreach (['accounts', 'global_grants', 'table_grants', 'column_grants', 'routine_grants', 'roles', 'proxies', 'security_flags'] as $kind) {
            if ($before[$kind] !== $after[$kind]) {
                throw new RuntimeException('Cambió un permiso o cuenta ajeno al alcance.');
            }
        }
        $withoutApplication = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => $row['GRANTEE'] !== "'canito_app_farmacia'@'127.0.0.1'"));
        if ($withoutApplication($before['schema_grants']) !== $withoutApplication($after['schema_grants'])
            || $snapshot !== CanitoProduction::snapshot($connection)
            || $accountFingerprints !== $pdo->query('SELECT User, Host, SHA2(Priv,256) AS fingerprint FROM mysql.global_priv ORDER BY User,Host')->fetchAll(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Cambió información no autorizada.');
        }
        $report = ['status' => 'ORIGINAL_DML_RESTORED', 'account' => 'canito_app_farmacia@127.0.0.1',
            'schema' => 'farmacia', 'privileges' => $actual, 'other_accounts_and_grants_unchanged' => true, 'data_and_schema_unchanged' => true];
    } else {
        putenv('CANITO_EXECUTION_MODE');
        $phase = 'BOOT_LARAVEL';
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $connections = config('database.connections');
        if (config('database.default') !== 'canito_application' || array_keys($connections) !== ['canito_application']
            || $connections['canito_application'] !== CanitoProductionApplicationProfile::connection(json_decode(file_get_contents(CanitoProductionApplicationProfile::FILE), true, 4, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Conexión de aplicación no exclusiva.');
        }
        $connection = DB::connection();
        $connection->beforeExecuting(static function (string $sql): void {
            if (preg_match('/\A\s*(SELECT|SHOW)\b/i', $sql) !== 1) {
                throw new RuntimeException('Diagnóstico de aplicación exclusivamente de lectura.');
            }
        });
        $phase = 'IDENTITY';
        $identity = (array) $connection->selectOne(CanitoProduction::IDENTITY_SQL);
        if ($identity['db'] !== 'farmacia' || (int) $identity['port'] !== 3306 || (int) $identity['server_id'] !== 1
            || $identity['account'] !== 'canito_app_farmacia@127.0.0.1' || $identity['version'] !== '10.11.16-MariaDB'
            || CanitoProduction::path($identity['datadir']) !== 'd:/xampp/mysql/data'
            || CanitoProduction::path($identity['basedir']) !== 'd:/xampp/mysql') {
            throw new RuntimeException('Instancia real de aplicación incorrecta.');
        }
        $phase = 'HISTORY_AND_MODELS';
        $files = array_keys($app->make('migrator')->getMigrationFiles(database_path('migrations')));
        $history = $app->make('migrator')->getRepository()->getRan();
        if (count($history) !== 41 || count($files) !== 41 || array_diff($files, $history) !== [] || array_diff($history, $files) !== []) {
            throw new RuntimeException('Historial o archivos de migración diferentes.');
        }
        $admin = User::with(['empleado', 'rol'])->findOrFail(1);
        if (! $admin->isActive() || ! $admin->isAdministrator() || config('hashing.rehash_on_login') !== false) {
            throw new RuntimeException('Administrador inactivo o protección del hash ausente.');
        }
        $models = [];
        foreach ([Producto::class => ['categoria', 'formaFarmaceutica', 'medida', 'unidadesComerciales', 'lotes'],
            UnidadComercial::class => ['producto', 'unidadFraccionamiento'], Categoria::class => ['productos'],
            FormaFarmaceutica::class => ['productos'], Umedida::class => ['productos'],
            Lote::class => ['producto', 'existenciasPresentacion'], ExistenciaPresentacion::class => ['lote', 'unidadComercial']] as $model => $relations) {
            $models[$model] = $model::with($relations)->limit(1)->get()->count();
        }
        $counts = [];
        foreach (['producto', 'unidad_comercial', 'categoria', 'forma_farmaceutica', 'umedida', 'proveedor', 'lote', 'existencia_presentacion', 'tipo_pago'] as $table) {
            $counts[$table] = $connection->table($table)->count();
        }
        $report = ['status' => 'PRODUCTION_APPLICATION_OK', 'identity' => $identity, 'laravel' => $app->version(), 'php' => PHP_VERSION,
            'environment' => config('app.env'), 'debug' => config('app.debug'), 'url' => config('app.url'), 'timezone' => config('app.timezone'),
            'configuration_cached' => $app->configurationIsCached(), 'routes_cached' => $app->routesAreCached(),
            'migrations' => count($history), 'pending_migrations' => 0, 'models' => $models, 'catalog_counts' => $counts,
            'admin' => ['id' => 1, 'active' => true, 'administrator' => true, 'password_rehash_disabled' => true],
            'session' => ['driver' => config('session.driver'), 'encrypted' => config('session.encrypt'), 'http_only' => config('session.http_only'), 'same_site' => config('session.same_site'), 'path' => config('session.path')],
            'cache' => config('cache.default'), 'routes' => $app['router']->getRoutes()->count(), 'production_writes' => 0];
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'ACTIVATION_STOPPED phase='.$phase.' class='.$exception::class.' source='.basename($exception->getFile()).' line='.$exception->getLine().PHP_EOL);
    exit(1);
}
