<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

use App\Models\Categoria;
use App\Support\CanitoCategoriaValidation;
use PHPUnit\TextUI\Application;
use Tests\Feature\CategoriaMariaDbTest;

ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$job = json_decode((string) fgets(STDIN), true, 32, JSON_THROW_ON_ERROR);
$profile = ($argv[1] ?? '') === '--worker' ? $job['profile'] : $job;
$private = str_replace('\\', '/', $profile['private_directory'] ?? '');
if (preg_match('~\AD:/respaldos_canito/produccion/categorias_validacion_[0-9]{8}_[0-9]{6}_[a-f0-9]{8}\z~', $private) !== 1 || ! is_dir($private.'/views')) {
    throw new RuntimeException('Directorio privado no aprobado.');
}
foreach (['APP_CONFIG_CACHE' => $private.'/unused-config.php', 'APP_ROUTES_CACHE' => $private.'/unused-routes.php', 'VIEW_COMPILED_PATH' => $private.'/views'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}

if (($argv[1] ?? '') === '--worker') {
    try {
        $context = new CanitoCategoriaValidation($profile);
        $context->bootApplication();
        $connection = $context->connection();
        $id = (string) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $owner = null;
        Categoria::creating(static function () use ($connection, $context, &$owner): void {
            $name = 'canito:categorias:'.substr(hash('sha256', $context->database()), 0, 32);
            $owner = (string) $connection->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$name])->owner;
            usleep(800000);
        });
        if ($context->request('GET', '/login', [], null)->getStatusCode() !== 200) {
            throw new RuntimeException('Sesión privada no disponible.');
        }
        fwrite(STDOUT, "READY\n");
        fflush(STDOUT);
        stream_set_timeout(STDIN, 15);
        if (trim((string) fgets(STDIN)) !== 'GO') {
            throw new RuntimeException('Barrera de concurrencia no válida.');
        }
        $started = hrtime(true);
        $response = $context->request('POST', '/catalogo/categorias/administrar', $job['data']);
        $status = $response->getStatusCode();
        if (! in_array($status, [302, 422], true)) {
            throw new RuntimeException('Estado concurrente inesperado.');
        }
        $identity = $context->verifyTargetIdentity();
        echo json_encode(['status' => 'OK', 'http_status' => $status, 'connection_id' => $id, 'lock_owner' => $owner,
            'milliseconds' => intdiv(hrtime(true) - $started, 1000000), 'read_only' => $identity['read_only'],
            'database' => $context->database(), 'queries' => $context->queries], JSON_THROW_ON_ERROR);
        exit(0);
    } catch (Throwable $error) {
        echo json_encode(['status' => 'STOPPED', 'error_class' => $error::class, 'code' => (string) $error->getCode()], JSON_THROW_ON_ERROR);
        exit(1);
    }
}

$context = null;
$exit = 1;
if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__).'/vendor/autoload.php');
}
try {
    $context = new CanitoCategoriaValidation($profile);
    CategoriaMariaDbTest::authorize($context);
    $exit = (new Application)->run(['phpunit', '--no-configuration', '--no-progress', '--no-output', '--do-not-cache-result',
        '--stop-on-failure', '--stop-on-error', dirname(__DIR__).'/tests/Feature/CategoriaMariaDbTest.php']);
    $context->report['phpunit_exit_code'] = $exit;
    if ($exit !== 0) {
        $context->report['status'] = 'FAILED';
    }
} catch (Throwable $error) {
    if ($context !== null) {
        $context->report['status'] = 'STOPPED';
        $context->report['error'] = ['class' => $error::class, 'code' => (string) $error->getCode()];
    }
} finally {
    if ($context !== null) {
        try {
            $context->finish();
        } catch (Throwable $error) {
            $context->report['status'] = 'FAILED_FINAL_VERIFICATION';
            $context->report['final_error_class'] = $error::class;
            $exit = 1;
        }
        $path = dirname(__DIR__).'/output/categorias_mariadb_'.$context->database().'.json';
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('No se sobrescribe un informe.');
        }
        fwrite($handle, json_encode($context->report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        fclose($handle);
        $hash = hash_file('sha256', $path);
        $handle = fopen($path.'.sha256', 'x');
        fwrite($handle, $hash.'  '.basename($path).PHP_EOL);
        fclose($handle);
        echo json_encode(['status' => $context->report['status'], 'report' => $path, 'sha256' => $hash, 'database' => $context->database(),
            'cases' => $context->report['cases'], 'failure' => $context->report['failure'] ?? null,
            'read_only_after' => $context->report['identity_target']['read_only'] ?? null], JSON_THROW_ON_ERROR);
    }
}
exit($exit);
