<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__).'/vendor/autoload.php';

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ProductoAdministracionService;
use App\Services\ProductoHistorialService;
use App\Support\CanitoFase4Database;
use Illuminate\Database\UniqueConstraintViolationException;
use PHPUnit\TextUI\Application;
use Tests\Feature\CanitoFase4PersistenceTest;

ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
ini_set('log_errors', '0');

$firstLine = fgets(STDIN);
$job = json_decode($firstLine, true, 16, JSON_THROW_ON_ERROR);

if (($argv[1] ?? '') === '--worker') {
    try {
        $context = new CanitoFase4Database($job['profile']);
        $application = $context->bootApplication();
        $connectionId = (string) $context->connection()->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $gate = static function (): void {
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            stream_set_timeout(STDIN, 15);
            if (trim((string) fgets(STDIN)) !== 'GO') {
                throw new RuntimeException('Barrera de concurrencia no autorizada.');
            }
        };
        $mode = $job['mode'];
        $data = $job['data'];
        if (! in_array($mode, ['create', 'update', 'duplicate_base'], true)) {
            throw new RuntimeException('Modo no autorizado.');
        }
        $constraint = null;
        $errors = [];
        if ($mode === 'duplicate_base') {
            $gate();
            try {
                $context->connection()->transaction(static function () use ($data): void {
                    $product = Producto::on('canito_fase4')->findOrFail($data['id']);
                    $unit = new UnidadComercial(['nombre' => 'Intento duplicado F4', 'sigla' => 'F4', 'estado' => 'ACTIVO', 'factor_conversion_base' => '1', 'es_unidad_base' => true, 'habilitada_compra' => false, 'habilitada_venta' => false, 'precio_venta' => null, 'cod_barra' => null, 'id_unidad_fraccionamiento' => null]);
                    $unit->setConnection('canito_fase4');
                    $unit->producto()->associate($product);
                    $unit->save();
                });
                throw new RuntimeException('Se admitió una segunda unidad base.');
            } catch (UniqueConstraintViolationException $e) {
                $constraint = $e->index;
                if ($constraint !== 'uq_uc_base') {
                    throw $e;
                }
                $status = 422;
            }
        } else {
            $application->bind(ProductoAdministracionService::class, static function ($app) use ($gate, $mode): ProductoAdministracionService {
                return new class($app->make(ProductoHistorialService::class), $gate, $mode) extends ProductoAdministracionService
                {
                    public function __construct(ProductoHistorialService $history, private readonly Closure $gate, private readonly string $mode)
                    {
                        parent::__construct($history);
                    }

                    public function registrar(array $data): Producto
                    {
                        if ($this->mode === 'create') {
                            ($this->gate)();
                        }

                        return parent::registrar($data);
                    }

                    public function actualizar(int|string $id, array $data): Producto
                    {
                        if ($this->mode === 'update') {
                            ($this->gate)();
                        }

                        return parent::actualizar($id, $data);
                    }
                };
            });
            $login = $context->request('GET', '/login', [], null);
            if ($login->getStatusCode() !== 200) {
                throw new RuntimeException('No se obtuvo la sesión privada del ejecutor.');
            }
            $response = $mode === 'create'
                ? $context->request('POST', '/catalogo/productos', $data)
                : $context->request('PATCH', '/catalogo/productos/'.$data['id'], $data['attributes']);
            $status = $response->getStatusCode();
            if ($status === 422) {
                $errors = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR)['errors'];
            } elseif ($status !== 302) {
                throw new RuntimeException('Respuesta inesperada del ejecutor concurrente.');
            }
        }
        $identity = $context->verifyTargetIdentity();
        echo json_encode(['status' => 'OK', 'http_status' => $status, 'connection_id' => $connectionId, 'constraint' => $constraint, 'errors' => $errors, 'read_only' => $identity['read_only'], 'database' => $context->database(), 'queries' => $context->queries], JSON_THROW_ON_ERROR);
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['status' => 'STOPPED', 'error_class' => $e::class, 'code' => (string) $e->getCode()], JSON_THROW_ON_ERROR);
        exit(1);
    }
}

$context = null;
$exitCode = 1;
$runnerOutput = '';
if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__).'/vendor/autoload.php');
}
try {
    $context = new CanitoFase4Database($job);
    $context->prepareCopy();
    require_once dirname(__DIR__).'/tests/Feature/CanitoFase4PersistenceTest.php';
    CanitoFase4PersistenceTest::authorize($context);
    ob_start();
    $exitCode = (new Application)->run(['phpunit', '--no-configuration', '--no-progress', '--no-output', '--do-not-cache-result', '--stop-on-failure', '--stop-on-error', dirname(__DIR__).'/tests/Feature/CanitoFase4PersistenceTest.php']);
    $runnerOutput = ob_get_clean();
    $context->report['phpunit_exit_code'] = $exitCode;
    if ($exitCode !== 0) {
        $context->report['status'] = 'FAILED';
    }
} catch (Throwable $e) {
    if (ob_get_level() > 0) {
        $runnerOutput .= ob_get_clean();
    }
    if ($context !== null) {
        $context->report['status'] = 'STOPPED';
        $context->report['error_class'] = $e::class;
        $context->report['error_code'] = (string) $e->getCode();
    }
    $exitCode = 1;
} finally {
    if ($context !== null) {
        try {
            $context->finish();
        } catch (Throwable $e) {
            $context->report['status'] = 'FAILED_FINAL_VERIFICATION';
            $context->report['final_error_class'] = $e::class;
            $context->report['final_error_code'] = (string) $e->getCode();
            $exitCode = 1;
        }
        $name = $context->database();
        $path = dirname(__DIR__).'/output/fase4_persistencia_'.$name.'.json';
        $report = json_encode($context->report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('El informe ya existe.');
        }
        fwrite($handle, $report);
        fclose($handle);
        $hash = hash_file('sha256', $path);
        $verify = fopen($path.'.sha256', 'x');
        if ($verify === false) {
            throw new RuntimeException('El archivo de verificación ya existe.');
        }
        fwrite($verify, $hash.'  '.basename($path).PHP_EOL);
        fclose($verify);
        if (! hash_equals($hash, hash_file('sha256', $path))) {
            throw new RuntimeException('El informe cambió después de calcular SHA-256.');
        }
        fwrite(STDERR, $runnerOutput);
        echo json_encode(['status' => $context->report['status'], 'report' => $path, 'sha256' => $hash, 'database' => $context->report['database_retained'], 'cases' => $context->report['cases'], 'active_case' => $context->report['active_case'] ?? null, 'source_unchanged' => $context->report['source_unchanged'] ?? null, 'cloned_original_rows_unchanged' => $context->report['cloned_original_rows_unchanged'] ?? null, 'read_only_after' => $context->report['identity_after']['read_only'] ?? null], JSON_THROW_ON_ERROR);
    } else {
        echo json_encode(['status' => 'STOPPED_BEFORE_CONNECTION']);
    }
}
exit($exitCode);
