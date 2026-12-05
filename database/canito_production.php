<?php

use App\Support\CanitoProduction;
use App\Support\CanitoProductionObserver;
use App\Support\CanitoSchemaAdequacy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

$options = getopt('', ['help', 'inspect', 'snapshot', 'check', 'after', 'stage:', 'execute', 'proof:', 'proof-sha256:', 'evidence:', 'restore-check:', 'backup-sha256:', 'source-snapshot:', 'source-sha256:']);
if (isset($options['help'])) {
    echo 'Preparación: --inspect | --snapshot | --check --stage=N | --execute --stage=N --proof=FILE --proof-sha256=SHA --evidence=FILE'.PHP_EOL;
    echo 'Comprobación física posterior sin escrituras: --check --stage=N --after.'.PHP_EOL;
    echo 'Restauración separada: --restore-check=farmacia_recuperacion_YYYYMMDD_HHMMSS --backup-sha256=SHA --source-snapshot=FILE --source-sha256=SHA'.PHP_EOL;
    echo 'Credenciales únicamente JSON por STDIN; nunca argumentos ni MYSQL_PWD.'.PHP_EOL;
    exit(0);
}

$phase = 'PHP';
$level = ob_get_level();
ob_start(static fn (string $output): string => '');
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    CanitoProduction::assertPhp();
    $actions = array_intersect(['inspect', 'snapshot', 'check', 'execute', 'restore-check'], array_keys($options));
    if (count($actions) !== 1 || ! CanitoProduction::enabled() || stream_isatty(STDIN)
        || (isset($options['after']) && ! isset($options['check']))) {
        throw new RuntimeException('Se requiere una acción explícita, modo PRODUCTION y entrada privada.');
    }
    $input = stream_get_contents(STDIN, 16385);
    if ($input === false || strlen($input) > 16384) {
        throw new RuntimeException('Entrada privada inválida.');
    }
    $credentials = json_decode($input, true, 8, JSON_THROW_ON_ERROR);
    unset($input);
    $phase = 'OBSERVER_CONNECT';
    if (isset($options['restore-check'])) {
        $database = $options['restore-check'];
        if (! preg_match('/^farmacia_recuperacion_\d{8}_\d{6}$/D', $database)
            || ($credentials['restore_port'] ?? null) !== 3317 || ($credentials['restore_user'] ?? null) !== 'root'
            || ! is_string($credentials['restore_password'] ?? null) || $credentials['restore_password'] === '') {
            throw new RuntimeException('La verificación exige otra instancia en 127.0.0.1:3317.');
        }
        $pdo = new PDO('mysql:host=127.0.0.1;port=3317;dbname='.$database.';charset=utf8mb4', 'root', $credentials['restore_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::ATTR_TIMEOUT => 5]);
        $identity = $pdo->query(CanitoProduction::IDENTITY_SQL)->fetch(PDO::FETCH_ASSOC);
        if ((int) $identity['port'] !== 3317 || (int) $identity['server_id'] !== 3317
            || $identity['db'] !== $database || $identity['version'] !== '10.11.16-MariaDB'
            || $identity['account'] !== 'root@127.0.0.1' || (int) $identity['read_only'] !== 1
            || CanitoProduction::path($identity['datadir']) !== 'd:/canito_mariadb_recuperacion/data'
            || CanitoProduction::path($identity['basedir']) !== 'd:/canito_mariadb_recuperacion/runtime') {
            throw new RuntimeException('La restauración no está aislada de producción y del ensayo aprobado.');
        }
        $source = CanitoProduction::checkedJson($options['source-snapshot'] ?? '', $options['source-sha256'] ?? '');
        $connection = new MySqlConnection($pdo, $database, '', ['driver' => 'mysql']);
        $restored = CanitoProduction::snapshot($connection, $database);
        if ($source !== $restored) {
            throw new RuntimeException('La restauración difiere del estado original: no continuar.');
        }
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (! preg_match('/^[a-z_-]+$/D', $table)) {
                throw new RuntimeException('Nombre de tabla no aprobado.');
            }
            $checks = $pdo->query('CHECK TABLE `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($checks as $check) {
                if ($check['Msg_type'] !== 'status' || $check['Msg_text'] !== 'OK') {
                    throw new RuntimeException('CHECK TABLE no es correcto.');
                }
            }
        }
        if (! preg_match('/^[a-f0-9]{64}$/D', $options['backup-sha256'] ?? '')) {
            throw new RuntimeException('Falta el SHA-256 del respaldo restaurado.');
        }
        $report = ['status' => 'OK', 'backup_sha256' => $options['backup-sha256'],
            'source_snapshot_sha256' => $options['source-sha256'],
            'restored_database' => $database, 'restored_port' => 3317,
            'all_columns_equal' => true, 'all_structure_equal' => true, 'check_table_ok' => true,
            'tables' => count($restored['tables']), 'verified_at' => date(DATE_ATOM)];
    } else {
        if (($credentials['observer_user'] ?? null) !== 'root' || ! is_string($credentials['observer_password'] ?? null)) {
            throw new RuntimeException('Se requiere observación administrativa privada.');
        }
        $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=farmacia;charset=utf8mb4', 'root', $credentials['observer_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::ATTR_TIMEOUT => 5]);
        $observer = new CanitoProductionObserver($pdo);
        $observation = $observer->inspect();
        if (isset($options['inspect'])) {
            $report = ['status' => 'READ_ONLY', 'identity' => $observation['identity'],
                'accounts' => array_map(static fn (array $account): array => array_diff_key($account, ['grantee' => true]), $observation['accounts']),
                'sessions' => count($observation['sessions']), 'transactions' => count($observation['transactions']),
                'proxies' => count($observation['proxies']), 'cross_schema_fks' => count($observation['cross_schema_fks']),
                'target_objects' => count($observation['target_objects']), 'external_executable_objects' => count($observation['external_executable_objects'])];
        } elseif (isset($options['snapshot'])) {
            $report = CanitoProduction::snapshot(new MySqlConnection($pdo, 'farmacia', '', ['driver' => 'mysql']));
        } else {
            $stage = filter_var($options['stage'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
            if (! is_int($stage) || ($credentials['executor_user'] ?? null) !== 'canito_adecuacion'
                || ! is_string($credentials['executor_password'] ?? null)) {
                throw new RuntimeException('Etapa o ejecutor inválidos.');
            }
            $phase = 'LARAVEL_BOOT';
            $app = require dirname(__DIR__).'/bootstrap/app.php';
            $app->beforeBootstrapping(RegisterProviders::class, static function (Application $app) use ($credentials): void {
                CanitoProduction::configure($app, $credentials['executor_password']);
            });
            $app->make(Kernel::class)->bootstrap();
            $phase = 'PRODUCTION_PRECONDITIONS';
            if (isset($options['check'])) {
                CanitoProduction::assertConfiguration(config('database.connections'), config('database.default'));
                $connection = $app->make('db')->connection();
                $identity = (array) $connection->selectOne(CanitoProduction::IDENTITY_SQL);
                CanitoProduction::assertIdentity($identity);
                CanitoProductionObserver::assertIsolation($observer->inspect(), (int) $identity['connection_id']);
                $snapshot = CanitoProduction::snapshot($connection);
                $completed = isset($options['after']) ? $stage : $stage - 1;
                CanitoProduction::assertHistory($snapshot['history'], $completed);
                CanitoSchemaAdequacy::verifyProductionState($completed);
                $report = ['status' => 'READ_ONLY_CHECK_OK', 'stage' => $stage, 'tables' => count($snapshot['tables']),
                    'completed_stages' => $completed,
                    'protected_rows_sha256' => CanitoSchemaAdequacy::protectedFingerprints()];
            } else {
                $proof = CanitoProduction::checkedJson($options['proof'] ?? '', $options['proof-sha256'] ?? '');
                $phase = 'EXECUTE_ONE_STAGE';
                $report = CanitoProduction::executeStage($stage, $observer, $proof, $options['evidence'] ?? '');
            }
        }
    }
    fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, 'PRODUCTION_STOPPED phase='.$phase.' class='.$exception::class.'; sin reintento ni reparación automática.'.PHP_EOL);
    exit(1);
} finally {
    unset($credentials, $pdo, $input);
    while (ob_get_level() > $level) {
        ob_end_clean();
    }
}
