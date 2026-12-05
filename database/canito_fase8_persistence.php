<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__).'/vendor/autoload.php';

use App\Models\User;
use App\Models\Venta;
use App\Services\ClienteVentaService;
use App\Services\ConversionPresentacionService;
use App\Services\ImporteCompraService;
use App\Services\InventarioFifoService;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use App\Services\VentaConfirmacionService;
use App\Services\VentaConsultaService;
use App\Services\VentaPagoService;
use App\Support\CanitoFase8Database;
use PHPUnit\TextUI\Application;
use Tests\Feature\CanitoFase8PersistenceTest;

ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$job = json_decode((string) fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);

if (($argv[1] ?? '') === '--worker') {
    try {
        $context = new CanitoFase8Database($job['profile']);
        $application = $context->bootApplication();
        if ($job['mode'] !== 'update') {
            throw new RuntimeException('Solo se admite concurrencia de confirmación de ventas.');
        }
        config(['presentaciones' => $job['data']['policy']]);
        $connectionId = (string) $context->connection()->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $lockTrace = [];
        $observe = static function (array $event) use (&$lockTrace): void {
            $lockTrace[] = $event;
        };
        $gate = static function (): void {
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            stream_set_timeout(STDIN, 15);
            if (trim((string) fgets(STDIN)) !== 'GO') {
                throw new RuntimeException('Barrera concurrente incorrecta.');
            }
        };
        $application->bind(VentaConfirmacionService::class, static function ($app) use ($gate, $observe): VentaConfirmacionService {
            return new class($app->make(VentaPagoService::class), $app->make(ClienteVentaService::class), $app->make(VentaConsultaService::class), $app->make(ImporteCompraService::class), $app->make(ConversionPresentacionService::class), $app->make(InventarioMatrizService::class), $app->make(InventarioFifoService::class), $app->make(InventarioMovimientoService::class), $gate, $observe) extends VentaConfirmacionService
            {
                public function __construct(VentaPagoService $payments, ClienteVentaService $clients, VentaConsultaService $queries,
                    ImporteCompraService $money, ConversionPresentacionService $conversion, InventarioMatrizService $matrix,
                    InventarioFifoService $lots, InventarioMovimientoService $movements, private readonly Closure $gate, private readonly Closure $observe)
                {
                    parent::__construct($payments, $clients, $queries, $money, $conversion, $matrix, $lots, $movements);
                }

                public function confirmar(array $datos, User $actor): Venta
                {
                    ($this->gate)();

                    return parent::confirmar($datos, $actor);
                }

                protected function bloquearCatalogo(): array
                {
                    $before = hrtime(true);
                    $catalog = parent::bloquearCatalogo();
                    ($this->observe)(['wait_ms' => intdiv(hrtime(true) - $before, 1000000),
                        'transaction_level' => (new Venta)->getConnection()->transactionLevel()]);
                    usleep(400000);

                    return $catalog;
                }
            };
        });
        if ($context->request('GET', '/login', [], null)->getStatusCode() !== 200) {
            throw new RuntimeException('Sesión privada no disponible.');
        }
        $response = $context->request('POST', '/ventas', $job['data']['attributes']);
        if (! in_array($response->getStatusCode(), [302, 422], true)) {
            throw new RuntimeException('Respuesta concurrente inesperada.');
        }
        $identity = $context->verifyTargetIdentity();
        echo json_encode(['status' => 'OK', 'http_status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'),
            'connection_id' => $connectionId, 'lock_trace' => $lockTrace, 'read_only' => $identity['read_only'],
            'os_pid' => $identity['os_pid'], 'database' => $context->database(), 'queries' => $context->queries], JSON_THROW_ON_ERROR);
        exit(0);
    } catch (Throwable $error) {
        echo json_encode(['status' => 'STOPPED', 'error_class' => $error::class, 'code' => (string) $error->getCode()], JSON_THROW_ON_ERROR);
        exit(1);
    }
}

$context = null;
$exitCode = 1;
if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__).'/vendor/autoload.php');
}
try {
    $context = new CanitoFase8Database($job);
    $context->prepareCopy();
    require_once dirname(__DIR__).'/tests/Feature/CanitoFase8PersistenceTest.php';
    CanitoFase8PersistenceTest::authorize($context);
    $exitCode = (new Application)->run(['phpunit', '--no-configuration', '--no-progress', '--no-output', '--do-not-cache-result', '--stop-on-failure', '--stop-on-error', dirname(__DIR__).'/tests/Feature/CanitoFase8PersistenceTest.php']);
    $context->report['phpunit_exit_code'] = $exitCode;
    if ($exitCode !== 0) {
        $context->report['status'] = 'FAILED';
    }
} catch (Throwable $error) {
    if ($context !== null) {
        $context->report['status'] = 'STOPPED';
        $context->report['error_class'] = $error::class;
        $context->report['error_code'] = (string) $error->getCode();
    }
    $exitCode = 1;
} finally {
    if ($context !== null) {
        try {
            $context->finish();
        } catch (Throwable $error) {
            $context->report['status'] = 'FAILED_FINAL_VERIFICATION';
            $context->report['final_error_class'] = $error::class;
            $context->report['final_error_code'] = (string) $error->getCode();
            $exitCode = 1;
        }
        $path = dirname(__DIR__).'/output/fase8_persistencia_'.$context->database().'.json';
        $report = json_encode($context->report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('El informe ya existe; no se sobrescribe.');
        }
        fwrite($handle, $report);
        fclose($handle);
        $hash = hash_file('sha256', $path);
        $verify = fopen($path.'.sha256', 'x');
        if ($verify === false) {
            throw new RuntimeException('La verificación ya existe; no se sobrescribe.');
        }
        fwrite($verify, $hash.'  '.basename($path).PHP_EOL);
        fclose($verify);
        if (! hash_equals($hash, hash_file('sha256', $path))) {
            throw new RuntimeException('El SHA-256 del informe no coincide.');
        }
        echo json_encode(['status' => $context->report['status'], 'report' => $path, 'sha256' => $hash,
            'database' => $context->report['database_retained'], 'cases' => $context->report['cases'],
            'active_case' => $context->report['active_case'] ?? null,
            'failure' => $context->report['failure'] ?? null,
            'source_unchanged' => $context->report['source_unchanged'] ?? null,
            'other_preserved_unchanged' => $context->report['other_preserved_unchanged'] ?? null,
            'phase4_preserved_unchanged' => $context->report['phase4_preserved_unchanged'] ?? null,
            'phase5_preserved_unchanged' => $context->report['phase5_preserved_unchanged'] ?? null,
            'cloned_original_rows_unchanged' => $context->report['cloned_original_rows_unchanged'] ?? null,
            'read_only_after' => $context->report['identity_target']['read_only'] ?? null], JSON_THROW_ON_ERROR);
    } else {
        echo json_encode(['status' => 'STOPPED_BEFORE_CONNECTION'], JSON_THROW_ON_ERROR);
    }
}
exit($exitCode);
