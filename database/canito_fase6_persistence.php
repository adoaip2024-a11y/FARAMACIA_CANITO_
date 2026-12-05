<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__).'/vendor/autoload.php';

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\ConversionPresentacionService;
use App\Services\InventarioFifoService;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use App\Services\PoliticaPresentacionService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use App\Support\CanitoFase6Database;
use PHPUnit\TextUI\Application;
use Tests\Feature\CanitoFase6PersistenceTest;

ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
ini_set('log_errors', '0');

$job = json_decode((string) fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);

if (($argv[1] ?? '') === '--worker') {
    try {
        $context = new CanitoFase6Database($job['profile']);
        $application = $context->bootApplication();
        $mode = $job['mode'];
        if (! in_array($mode, ['create', 'update'], true)) {
            throw new RuntimeException('Modo concurrente no autorizado.');
        }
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
                throw new RuntimeException('Barrera de concurrencia incorrecta.');
            }
        };
        $application->bind(UnidadComercialAdministracionService::class, static function ($app) use ($gate, $observe, $mode): UnidadComercialAdministracionService {
            return new class($app->make(ConversionPresentacionService::class), $app->make(UnidadComercialHistorialService::class), $app->make(PoliticaPresentacionService::class), $gate, $observe, $mode) extends UnidadComercialAdministracionService
            {
                public function __construct(
                    ConversionPresentacionService $conversion,
                    UnidadComercialHistorialService $history,
                    PoliticaPresentacionService $policy,
                    private readonly Closure $gate,
                    private readonly Closure $observe,
                    private readonly string $mode,
                ) {
                    parent::__construct($conversion, $history, $policy);
                }

                public function registrar(int|string $idProducto, array $data): UnidadComercial
                {
                    if ($this->mode === 'create') {
                        ($this->gate)();
                    }

                    return parent::registrar($idProducto, $data);
                }

                public function actualizar(int|string $idProducto, int|string $idUnidad, array $data): UnidadComercial
                {
                    if ($this->mode === 'update') {
                        ($this->gate)();
                    }

                    return parent::actualizar($idProducto, $idUnidad, $data);
                }

                protected function bloquearProducto(string $connection, int|string $idProducto): Producto
                {
                    $before = hrtime(true);
                    $product = parent::bloquearProducto($connection, $idProducto);
                    ($this->observe)(['product' => (string) $idProducto, 'wait_ms' => intdiv(hrtime(true) - $before, 1000000), 'transaction_level' => $product->getConnection()->transactionLevel()]);
                    usleep(400000);

                    return $product;
                }
            };
        });
        if ($mode === 'update') {
            $application->bind(InventarioMovimientoService::class, static function ($app) use ($gate, $observe): InventarioMovimientoService {
                return new class($app->make(ConversionPresentacionService::class), $app->make(InventarioMatrizService::class), $app->make(InventarioFifoService::class), $app->make(PoliticaPresentacionService::class), $gate, $observe) extends InventarioMovimientoService
                {
                    public function __construct(
                        ConversionPresentacionService $conversion,
                        InventarioMatrizService $matrix,
                        InventarioFifoService $fifo,
                        PoliticaPresentacionService $policy,
                        private readonly Closure $gate,
                        private readonly Closure $observe,
                    ) {
                        parent::__construct($conversion, $matrix, $fifo, $policy);
                    }

                    public function ejecutar(int|string $producto, string $clave, User $usuario, Closure $coincide, Closure $crear): object
                    {
                        ($this->gate)();

                        return parent::ejecutar($producto, $clave, $usuario, $coincide, $crear);
                    }

                    protected function bloquearProducto(string $conexion, int|string $producto): Producto
                    {
                        $before = hrtime(true);
                        $product = parent::bloquearProducto($conexion, $producto);
                        ($this->observe)(['product' => (string) $producto, 'wait_ms' => intdiv(hrtime(true) - $before, 1000000), 'transaction_level' => $product->getConnection()->transactionLevel()]);
                        usleep(400000);

                        return $product;
                    }
                };
            });
        }
        if ($context->request('GET', '/login', [], null)->getStatusCode() !== 200) {
            throw new RuntimeException('No se inició la sesión privada.');
        }
        $data = $job['data'];
        if ($mode === 'update' && ! in_array($data['action'] ?? null, ['ajustes', 'salidas-fifo'], true)) {
            throw new RuntimeException('Acción concurrente fuera del alcance de inventario.');
        }
        $path = $mode === 'create' ? '/catalogo/productos/'.$data['product'].'/presentaciones'
            : '/inventario/productos/'.$data['product'].'/'.$data['action'];
        $response = $context->request('POST', $path, $data['attributes']);
        $status = $response->getStatusCode();
        if (! in_array($status, [302, 422], true)) {
            throw new RuntimeException('Respuesta inesperada en concurrencia.');
        }
        $errors = $status === 422 ? json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR)['errors'] : [];
        $identity = $context->verifyTargetIdentity();
        echo json_encode(['status' => 'OK', 'http_status' => $status, 'errors' => $errors, 'connection_id' => $connectionId,
            'location' => $response->headers->get('Location'),
            'lock_trace' => $lockTrace, 'read_only' => $identity['read_only'], 'os_pid' => $identity['os_pid'],
            'database' => $context->database(), 'queries' => $context->queries], JSON_THROW_ON_ERROR);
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
    $context = new CanitoFase6Database($job);
    $context->prepareCopy();
    require_once dirname(__DIR__).'/tests/Feature/CanitoFase6PersistenceTest.php';
    CanitoFase6PersistenceTest::authorize($context);
    $exitCode = (new Application)->run(['phpunit', '--no-configuration', '--no-progress', '--no-output', '--do-not-cache-result', '--stop-on-failure', '--stop-on-error', dirname(__DIR__).'/tests/Feature/CanitoFase6PersistenceTest.php']);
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
        $path = dirname(__DIR__).'/output/fase6_persistencia_'.$context->database().'.json';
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
            'cloned_original_rows_unchanged' => $context->report['cloned_original_rows_unchanged'] ?? null,
            'read_only_after' => $context->report['identity_target']['read_only'] ?? null], JSON_THROW_ON_ERROR);
    } else {
        echo json_encode(['status' => 'STOPPED_BEFORE_CONNECTION'], JSON_THROW_ON_ERROR);
    }
}
exit($exitCode);
