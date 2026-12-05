<?php

use App\Support\CanitoExecutionFence;
use App\Support\CanitoRehearsal;
use App\Support\CanitoSchemaAdequacy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

$options = getopt('', ['help', 'maintenance', 'check', 'stage:', 'execute']);
if (isset($options['help'])) {
    echo 'Uso: php database/canito_rehearsal.php --stage=1..12 --execute'.PHP_EOL;
    echo 'Preparación: --maintenance; verificación sin DDL/DML: --check.'.PHP_EOL;
    echo 'Credenciales JSON por entrada estándar; exige CANITO_EXECUTION_MODE=REHEARSAL y CANITO_BACKUP_EVIDENCE.'.PHP_EOL;
    exit(0);
}

$stage = filter_var($options['stage'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$execute = array_key_exists('execute', $options);
$maintenance = array_key_exists('maintenance', $options);
$check = array_key_exists('check', $options);
if ((int) $execute + (int) $maintenance + (int) $check !== 1
    || ($execute && ($stage === false || $stage === null))
    || (! $execute && array_key_exists('stage', $options))) {
    fwrite(STDERR, 'Se requiere una etapa explícita y --execute; no se ha iniciado Laravel.'.PHP_EOL);
    exit(2);
}

$password = '';
$phase = 'PHP_SETTINGS';
$outputLevel = ob_get_level();
ob_start(static fn (string $output): string => '');
register_shutdown_function(static function () use ($outputLevel): void {
    if (error_get_last() !== null && in_array(error_get_last()['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > $outputLevel) {
            ob_end_clean();
        }
        fwrite(STDERR, 'Ensayo detenido: fallo PHP; no se publican detalles sensibles.'.PHP_EOL);
    }
});
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    CanitoRehearsal::assertSecurePhpRuntime();
    $phase = 'CREDENTIAL_INPUT';
    foreach (['MYSQL_PWD', 'CANITO_REHEARSAL_PASSWORD'] as $variable) {
        if (getenv($variable) !== false && getenv($variable) !== '') {
            throw new RuntimeException('No se aceptan contraseñas en variables de entorno.');
        }
    }
    if (stream_isatty(STDIN)) {
        throw new RuntimeException('Use el auxiliar operativo para enviar credenciales mediante una tubería privada.');
    }
    $input = stream_get_contents(STDIN, 16385);
    if ($input === false || strlen($input) > 16384) {
        throw new RuntimeException('Entrada de credenciales inválida.');
    }
    $password = CanitoRehearsal::passwordFromInput($input);
    unset($input);
    if (! CanitoRehearsal::enabled() || $password === '' || ! is_dir(CanitoRehearsal::ROOT.'/laravel-storage/framework')) {
        throw new RuntimeException('Faltan modo, contraseña o almacenamiento de la instancia independiente.');
    }
    $phase = 'LARAVEL_BOOT';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->useStoragePath(CanitoRehearsal::ROOT.'/laravel-storage');
    $app->beforeBootstrapping(RegisterProviders::class, static function (Application $app) use ($password): void {
        CanitoRehearsal::configure($app, $password);
    });
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $report = ['status' => 'OK', 'action' => $maintenance ? 'maintenance' : ($check ? 'check' : 'stage'),
        'database' => CanitoRehearsal::DATABASE, 'port' => CanitoRehearsal::PORT];
    if ($maintenance) {
        $phase = 'MAINTENANCE';
        $result = $kernel->call('down', ['--retry' => 60, '--no-interaction' => true]);
        if ($result !== 0) {
            throw new RuntimeException('Fallo de mantenimiento.');
        }
    } elseif ($check) {
        $phase = 'TARGET_AND_FENCE';
        CanitoRehearsal::assertConfiguredTarget();
        $connection = DB::connection();
        CanitoRehearsal::assertServer($connection);
        CanitoExecutionFence::assertIsolation($connection);
        $report['protected_rows_sha256'] = CanitoSchemaAdequacy::protectedFingerprints();
    } else {
        $phase = 'MIGRATION_STAGE';
        if (CanitoRehearsal::executeStage($stage) !== 0) {
            throw new RuntimeException('Fallo de etapa.');
        }
        $report['stage'] = $stage;
    }
    fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable) {
    @file_put_contents('D:/canito_mariadb_ensayo/logs/php-runner.log', gmdate('Y-m-d\TH:i:s\Z').' REHEARSAL_STOPPED '.$phase.PHP_EOL, FILE_APPEND | LOCK_EX);
    fwrite(STDERR, 'Ensayo detenido. Código seguro: '.$phase.'; no reintentar automáticamente.'.PHP_EOL);
    exit(1);
} finally {
    unset($password, $input);
    while (ob_get_level() > $outputLevel) {
        ob_end_clean();
    }
}
