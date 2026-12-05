<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PDO;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Private disposable harness, reusing the approved 3317 executor. */
class CanitoCategoriaValidation extends CanitoFase4Database
{
    private Application $categoryApp;

    private array $webCookies = [];

    private array $originalKeys = [];

    public function __construct(#[\SensitiveParameter] private readonly array $job)
    {
        if (! is_int($job['expected_pid'] ?? null) || $job['expected_pid'] < 1) {
            throw new RuntimeException('Falta el PID verificado de 3317.');
        }
        parent::__construct($job);
    }

    public function identity(PDO $pdo, string $database): array
    {
        $identity = parent::identity($pdo, $database);
        if (trim((string) file_get_contents('D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid')) !== (string) $this->job['expected_pid']) {
            throw new RuntimeException('Cambió el PID de 3317.');
        }

        return $identity + ['os_pid' => $this->job['expected_pid']];
    }

    public static function assertCategorySql(string $sql, array $tables): void
    {
        parent::assertApplicationSql($sql, $tables);
        if (preg_match('/\A\s*(insert\s+into|update)\s+`?([a-z_]+)`?/i', $sql, $match) === 1) {
            $allowed = strtolower($match[1]) === 'update' ? ['categoria']
                : ['categoria', 'producto', 'unidad_comercial', 'forma_farmaceutica', 'umedida', 'rol', 'empleado', 'usuario'];
            if (! in_array($match[2], $allowed, true)) {
                throw new RuntimeException('Escritura fuera de los registros sintéticos autorizados.');
            }
        }
    }

    public function bootApplication(): Application
    {
        $app = parent::bootApplication();
        $this->categoryApp = $app;
        $tables = array_merge(array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']),
            ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations']);
        $this->connection()->beforeExecuting(static function (string $sql) use ($tables): void {
            self::assertCategorySql($sql, $tables);
        });
        $app->make('config')->set('hashing.rehash_on_login', false);

        return $app;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_categoria_concurrency.ps1';
    }

    public function html(string $method, string $path, array $data = [], ?int $actor = 1): Response
    {
        $app = $this->categoryApp;
        $app->make('auth')->forgetGuards();
        if ($actor !== null) {
            $app->make('auth')->guard()->setUser(User::findOrFail($actor));
        }
        if (! in_array($method, ['GET', 'HEAD'], true)) {
            $data['_token'] = $app->make('session')->token();
        }
        $request = Request::create('http://canito-fase4.invalid'.$path, $method, $data, $this->webCookies, [], ['HTTP_ACCEPT' => 'text/html']);
        $app->instance('request', $request);
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->webCookies[$cookie->getName()] = $cookie->getValue();
        }
        $kernel->terminate($request, $response);

        return $response;
    }

    public function capture(string $name, Response $response): void
    {
        if ($response->getStatusCode() !== 200 || preg_match('/\A[a-z0-9_]+\z/', $name) !== 1) {
            throw new RuntimeException('Pantalla de evidencia no válida.');
        }
        $html = CanitoFase9Database::redactEvidenceHtml($response->getContent());
        $user = User::with('empleado')->findOrFail(1);
        $html = str_replace([e($user->login), e($user->empleado->fullName())], ['[administrador de la copia]', '[administrador de la copia]'], $html);
        $path = dirname(__DIR__, 2).'/output/categorias_'.$this->database().'_'.$name.'.html';
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('No se sobrescribe evidencia.');
        }
        fwrite($handle, $html);
        fclose($handle);
        $this->report['pages'][] = ['name' => $name, 'file' => $path, 'sha256' => hash_file('sha256', $path)];
    }

    public function rememberOriginalRows(): void
    {
        $snapshot = $this->targetSnapshot();
        $this->report['restored_before_tests'] = $snapshot;
        foreach ($snapshot['tables'] as $name => $meta) {
            $primary = array_column(array_values(array_filter($meta['structure']['indexes'], static fn (array $i): bool => $i['INDEX_NAME'] === 'PRIMARY')), 'COLUMN_NAME');
            $this->originalKeys[$name] = ['columns' => $primary,
                'keys' => $this->connection()->table($name)->select($primary)->orderBy($primary[0])->get()->map(static fn (object $row): array => (array) $row)->all()];
        }
    }

    public function verifyOriginalRows(): bool
    {
        $current = $this->targetSnapshot();
        foreach ($this->originalKeys as $name => $meta) {
            if ($current['tables'][$name]['structure_sha256'] !== $this->report['restored_before_tests']['tables'][$name]['structure_sha256']) {
                return false;
            }
            $query = $this->connection()->table($name)->where(static function ($query) use ($meta): void {
                $query->whereRaw('0=1');
                foreach ($meta['keys'] as $key) {
                    $query->orWhere(static function ($query) use ($key): void {
                        foreach ($key as $column => $value) {
                            $query->where($column, $value);
                        }
                    });
                }
            });
            foreach ($meta['columns'] as $column) {
                $query->orderBy($column);
            }
            $hash = hash_init('sha256');
            $rows = $query->get();
            foreach ($rows as $row) {
                foreach ((array) $row as $value) {
                    hash_update($hash, $value === null ? 'N;' : 'S'.strlen((string) $value).':'.$value.';');
                }
            }
            $before = $this->report['restored_before_tests']['tables'][$name];
            if ($rows->count() !== $before['row_count'] || hash_final($hash) !== $before['rows_sha256']) {
                return false;
            }
        }

        return true;
    }
}
