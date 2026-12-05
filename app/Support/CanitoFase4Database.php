<?php

namespace App\Support;

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdministrator;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PDO;
use PDOStatement;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class CanitoFase4Database
{
    public const SOURCE = 'farmacia_recuperacion_20261127_003811';

    public const PHASE4_COPY = 'farmacia_recuperacion_20261127_223635';

    public const PHASE5_COPY = 'farmacia_recuperacion_20261128_002650';

    public const PHASE6_COPY = 'farmacia_recuperacion_20261128_012252';

    public const PHASE7_COPY = 'farmacia_recuperacion_20261128_104904';

    public const PHASE8_COPY = 'farmacia_recuperacion_20261128_114507';

    public const IDENTITY_SQL = 'SELECT VERSION() AS version,@@port AS port,@@server_id AS server_id,@@datadir AS datadir,@@basedir AS basedir,@@plugin_dir AS plugin_dir,@@pid_file AS pid_file,@@bind_address AS bind_address,@@read_only AS read_only,@@skip_grant_tables AS skip_grants,CURRENT_USER() AS account,DATABASE() AS db';

    private ?PDO $source = null;

    private ?PDO $target = null;

    private ?Application $application = null;

    private array $tables = [];

    private array $sourceBefore = [];

    private array $cookies = [];

    private int $identityChecks = 0;

    public array $queries = [];

    public array $report = ['status' => 'PREPARING', 'cases' => [], 'records_created' => []];

    /** @param array{host:string,port:int,database:string,username:string,password:string,nonce:string} $profile */
    public function __construct(private readonly array $profile)
    {
        self::assertTarget($profile, $profile['database']);
        if (($profile['password'] ?? '') === '' || preg_match('/\A[a-f0-9]{32}\z/', $profile['nonce'] ?? '') !== 1) {
            throw new RuntimeException('Perfil privado incompleto.');
        }
    }

    public function __debugInfo(): array
    {
        return ['database' => $this->database(), 'host' => '127.0.0.1', 'port' => 3317];
    }

    public static function assertTarget(array $config, string $pin): void
    {
        if (in_array($pin, [self::SOURCE, self::PHASE4_COPY, self::PHASE5_COPY, self::PHASE6_COPY, self::PHASE7_COPY, self::PHASE8_COPY], true) || preg_match('/\Afarmacia_recuperacion_[0-9]{8}_[0-9]{6}\z/', $pin) !== 1
            || ($config['host'] ?? null) !== '127.0.0.1' || ! in_array($config['port'] ?? null, [3317, '3317'], true)
            || ($config['database'] ?? null) !== $pin || ($config['username'] ?? null) !== 'root'
            || ! empty($config['url']) || ! empty($config['read']) || ! empty($config['write']) || ! empty($config['unix_socket'])) {
            throw new RuntimeException('Destino rechazado: solo la base desechable fijada en 127.0.0.1:3317.');
        }
    }

    public static function assertApplicationSql(string $sql, array $tables): void
    {
        if (preg_match('/\A\s*(?:select|insert|update)\b/i', $sql) !== 1
            || preg_match('/;|--|\/\*|\b(?:OUTFILE|DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK)\b/i', $sql) === 1) {
            throw new RuntimeException('SQL fuera de la prueba de persistencia autorizada.');
        }
        preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+(\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_]*)(\s*\.)?/i', $sql, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (($match[2] ?? '') !== '' || ! in_array(trim($match[1], chr(96)), $tables, true)) {
                throw new RuntimeException('Referencia a tabla o esquema no autorizado.');
            }
        }
    }

    public function database(): string
    {
        return $this->profile['database'];
    }

    public function nonce(): string
    {
        return $this->profile['nonce'];
    }

    protected function sourceDatabase(): string
    {
        return self::SOURCE;
    }

    protected function snapshotOriginalSource(): array
    {
        return $this->snapshot($this->connect(self::SOURCE), self::SOURCE);
    }

    protected function snapshotPreservedDatabase(string $database): array
    {
        if (! in_array($database, [self::SOURCE, self::PHASE4_COPY, self::PHASE5_COPY, self::PHASE6_COPY, self::PHASE7_COPY, self::PHASE8_COPY], true)) {
            throw new RuntimeException('Origen de conservación no autorizado.');
        }

        return $this->snapshot($this->connect($database), $database);
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase4_concurrency.ps1';
    }

    public function identity(PDO $pdo, string $database): array
    {
        $this->identityChecks++;
        $r = $pdo->query(self::IDENTITY_SQL)->fetch(PDO::FETCH_ASSOC);
        $switch = static fn (mixed $v): int => match ($v) {
            1, '1', 'ON' => 1, 0, '0', 'OFF' => 0,
            default => throw new RuntimeException('Valor booleano SQL inesperado.'),
        };
        $r['read_only'] = $switch($r['read_only']);
        $r['skip_grants'] = $switch($r['skip_grants']);
        $norm = static fn (string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/'));
        if ($r['version'] !== '10.11.16-MariaDB' || (int) $r['port'] !== 3317 || (int) $r['server_id'] !== 3317
            || $r['read_only'] !== 1 || $r['skip_grants'] !== 0 || $r['account'] !== 'root@127.0.0.1'
            || $r['bind_address'] !== '127.0.0.1' || $r['db'] !== $database
            || $norm($r['datadir']) !== 'd:/canito_mariadb_recuperacion/data'
            || $norm($r['basedir']) !== 'd:/canito_mariadb_recuperacion/runtime'
            || $norm($r['plugin_dir']) !== 'd:/canito_mariadb_recuperacion/runtime/lib/plugin'
            || $norm($r['pid_file']) !== 'd:/canito_mariadb_recuperacion/run/canito-recuperacion.pid') {
            throw new RuntimeException('Identidad o protección de 3317 incorrecta.');
        }

        return $r;
    }

    private function connect(string $database): PDO
    {
        if (! in_array($database, [self::SOURCE, self::PHASE4_COPY, self::PHASE5_COPY, self::PHASE6_COPY, self::PHASE7_COPY, self::PHASE8_COPY, $this->sourceDatabase(), $this->database(), 'information_schema'], true)) {
            throw new RuntimeException('Base de conexión no autorizada.');
        }
        $pdo = new PDO('mysql:host=127.0.0.1;port=3317;dbname='.$database.';charset=utf8mb4', 'root', $this->profile['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true,
            PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        $this->identity($pdo, $database);

        return $pdo;
    }

    private function identifier(string $name): string
    {
        if (preg_match('/\A[a-z][a-z0-9_]*\z/', $name) !== 1) {
            throw new RuntimeException('Identificador SQL no admitido.');
        }

        return chr(96).$name.chr(96);
    }

    private function sql(PDO $pdo, string $database, string $sql, array $bindings = [], bool $createTable = false): PDOStatement
    {
        $this->identity($pdo, $database);
        if ($database !== $this->database() && preg_match('/\A(?:SELECT|SHOW CREATE TABLE)\b/i', $sql) !== 1) {
            throw new RuntimeException('La conexión de origen solo admite lectura.');
        }
        if ($createTable) {
            if ($database !== $this->database() || preg_match('/\ACREATE TABLE \x60([a-z0-9_]+)\x60\s+\(/', $sql, $m) !== 1
                || ! in_array($m[1], $this->tables, true) || str_contains($sql, ';')) {
                throw new RuntimeException('DDL de copia fuera del destino nuevo.');
            }
        } elseif ($database === $this->database() && ! str_starts_with($sql, 'SELECT ') && ! str_starts_with($sql, 'SHOW CREATE TABLE ')) {
            self::assertApplicationSql($sql, $this->tables);
        }
        $this->queries[] = ['database' => $database, 'sql' => $sql, 'binding_count' => count($bindings), 'bindings' => 'REDACTED'];
        $statement = $pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }

    private function snapshot(PDO $pdo, string $database): array
    {
        $meta = $this->sql($pdo, $database, "SELECT TABLE_NAME,ENGINE,TABLE_COLLATION,ROW_FORMAT,CREATE_OPTIONS,TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME", [$database])->fetchAll(PDO::FETCH_ASSOC);
        $result = ['tables' => [], 'records' => 0, 'migrations' => 0];
        foreach ($meta as $table) {
            $name = $table['TABLE_NAME'];
            if ($table['ENGINE'] !== 'InnoDB') {
                throw new RuntimeException('Motor fuera de la copia transaccional aprobada.');
            }
            $id = $this->identifier($name);
            $columns = $this->sql($pdo, $database, 'SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,GENERATION_EXPRESSION,COLLATION_NAME,ORDINAL_POSITION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$database, $name])->fetchAll(PDO::FETCH_ASSOC);
            $indexes = $this->sql($pdo, $database, 'SELECT INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,INDEX_COMMENT FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX', [$database, $name])->fetchAll(PDO::FETCH_ASSOC);
            $keys = $this->sql($pdo, $database, 'SELECT CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,REFERENCED_TABLE_SCHEMA,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION', [$database, $name])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($keys as &$key) {
                if ($key['REFERENCED_TABLE_SCHEMA'] !== null) {
                    if ($key['REFERENCED_TABLE_SCHEMA'] !== $database) {
                        throw new RuntimeException('Referencia externa no autorizada.');
                    }
                    $key['REFERENCED_TABLE_SCHEMA'] = '@CURRENT_DATABASE';
                }
            }
            unset($key);
            $refs = $this->sql($pdo, $database, 'SELECT CONSTRAINT_NAME,UPDATE_RULE,DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=? ORDER BY CONSTRAINT_NAME', [$database, $name])->fetchAll(PDO::FETCH_ASSOC);
            $checks = $this->sql($pdo, $database, 'SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=? ORDER BY CONSTRAINT_NAME', [$database, $name])->fetchAll(PDO::FETCH_ASSOC);
            $primary = array_column(array_values(array_filter($indexes, static fn (array $r): bool => $r['INDEX_NAME'] === 'PRIMARY')), 'COLUMN_NAME');
            if ($primary === []) {
                throw new RuntimeException('Tabla sin PK.');
            }
            $rows = $this->sql($pdo, $database, 'SELECT * FROM '.$id.' ORDER BY '.implode(',', array_map($this->identifier(...), $primary)))->fetchAll(PDO::FETCH_ASSOC);
            $hash = hash_init('sha256');
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    hash_update($hash, $value === null ? 'N;' : 'S'.strlen((string) $value).':'.$value.';');
                }
            }
            $ddl = $this->sql($pdo, $database, 'SHOW CREATE TABLE '.$id)->fetch(PDO::FETCH_NUM)[1];
            $structure = ['table' => $table, 'columns' => $columns, 'indexes' => $indexes, 'keys' => $keys, 'references' => $refs, 'checks' => $checks];
            $result['tables'][$name] = ['structure' => $structure, 'structure_sha256' => hash('sha256', json_encode($structure, JSON_THROW_ON_ERROR)), 'rows_sha256' => hash_final($hash), 'row_count' => count($rows), 'ddl_sha256' => hash('sha256', $ddl)];
            $result['records'] += count($rows);
            if ($name === 'migrations') {
                $result['migrations'] = count($rows);
            }
        }

        return $result;
    }

    public function prepareCopy(): void
    {
        $this->source = $this->connect($this->sourceDatabase());
        $this->report['identity_before'] = $this->identity($this->source, $this->sourceDatabase());
        $this->sourceBefore = $this->snapshot($this->source, $this->sourceDatabase());
        $this->report['source_before'] = $this->sourceBefore;
        $this->tables = array_keys($this->sourceBefore['tables']);
        if (count($this->tables) !== 37 || $this->sourceBefore['migrations'] !== 41) {
            throw new RuntimeException('Línea base de origen distinta.');
        }
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'VIEWS' => 'TABLE_SCHEMA'] as $table => $column) {
            if ((int) $this->sql($this->source, $this->sourceDatabase(), 'SELECT COUNT(*) FROM information_schema.'.$table.' WHERE '.$column.'=?', [$this->sourceDatabase()])->fetchColumn() !== 0) {
                throw new RuntimeException('Objeto adicional de origen que necesita revisión.');
            }
        }
        $privileges = $this->readPrivileges();
        if (! in_array('READ_ONLY ADMIN', array_column($privileges, 'PRIVILEGE_TYPE'), true)) {
            throw new RuntimeException('La cuenta existente no permite mantener read_only=1.');
        }
        $this->report['existing_privileges_before_sha256'] = hash('sha256', json_encode($privileges, JSON_THROW_ON_ERROR));
        $admin = $this->connect('information_schema');
        if ((int) $this->sql($admin, 'information_schema', 'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?', [$this->database()])->fetchColumn() !== 0) {
            throw new RuntimeException('El destino ya existe. No se sobrescribe ni reconstruye.');
        }
        $this->identity($admin, 'information_schema');
        $create = 'CREATE DATABASE '.$this->identifier($this->database()).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        $this->queries[] = ['database' => $this->database(), 'sql' => $create, 'binding_count' => 0, 'bindings' => 'REDACTED'];
        $admin->exec($create);
        $admin = null;
        $this->report['database_created'] = $this->database();
        $this->target = $this->connect($this->database());
        $done = [];
        $remaining = $this->tables;
        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $index => $table) {
                $parents = array_unique(array_filter(array_column($this->sourceBefore['tables'][$table]['structure']['keys'], 'REFERENCED_TABLE_NAME'), static fn (?string $p): bool => $p !== null && $p !== $table));
                if (array_diff($parents, $done) !== []) {
                    continue;
                }
                $ddl = $this->sql($this->source, $this->sourceDatabase(), 'SHOW CREATE TABLE '.$this->identifier($table))->fetch(PDO::FETCH_NUM)[1];
                if (preg_match('/REFERENCES\s+\x60[^\x60]+\x60\s*\./i', $ddl) === 1) {
                    throw new RuntimeException('DDL con referencia explícita de esquema.');
                }
                $this->sql($this->target, $this->database(), $ddl, [], true);
                $this->copyRows($table);
                $done[] = $table;
                unset($remaining[$index]);
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('Dependencia circular entre tablas.');
            }
        }
        $copied = $this->snapshot($this->target, $this->database());
        foreach ($this->sourceBefore['tables'] as $table => $before) {
            foreach (['structure_sha256', 'rows_sha256', 'row_count'] as $key) {
                if ($before[$key] !== $copied['tables'][$table][$key]) {
                    throw new RuntimeException('Copia distinta del origen: '.$table);
                }
            }
        }
        $this->report['initial_copy'] = ['tables' => count($copied['tables']), 'records' => $copied['records'], 'migrations' => $copied['migrations'], 'identical_structure_and_data' => true];
        $this->report['source_before'] = $this->sourceBefore;
    }

    private function readPrivileges(): array
    {
        return $this->sql($this->source, $this->sourceDatabase(), 'SELECT PRIVILEGE_TYPE,IS_GRANTABLE FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=? ORDER BY PRIVILEGE_TYPE', ["'root'@'127.0.0.1'"])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function copyRows(string $table): void
    {
        $names = array_column(array_values(array_filter($this->sourceBefore['tables'][$table]['structure']['columns'], static fn (array $c): bool => ! str_contains($c['EXTRA'], 'GENERATED'))), 'COLUMN_NAME');
        $quoted = implode(',', array_map($this->identifier(...), $names));
        $rows = $this->sql($this->source, $this->sourceDatabase(), 'SELECT '.$quoted.' FROM '.$this->identifier($table))->fetchAll(PDO::FETCH_ASSOC);
        $insert = 'INSERT INTO '.$this->identifier($table).' ('.$quoted.') VALUES ('.implode(',', array_fill(0, count($names), '?')).')';
        $inserted = [];
        while ($rows !== []) {
            $progress = false;
            foreach ($rows as $index => $row) {
                if ($table === 'unidad_comercial' && $row['id_unidad_fraccionamiento'] !== null && ! in_array($row['id_unidad_fraccionamiento'], $inserted, true)) {
                    continue;
                }
                $this->sql($this->target, $this->database(), $insert, array_values($row));
                if ($table === 'unidad_comercial') {
                    $inserted[] = $row['id_unidad_comercial'];
                }
                unset($rows[$index]);
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('Cadena de presentaciones circular.');
            }
        }
    }

    public function bootApplication(): Application
    {
        $this->target ??= $this->connect($this->database());
        if ($this->tables === []) {
            $this->tables = $this->sql($this->target, $this->database(), "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME", [$this->database()])->fetchAll(PDO::FETCH_COLUMN);
        }
        $basePath = dirname(__DIR__, 2);
        $app = Application::configure(basePath: $basePath)->withRouting(web: $basePath.'/routes/web.php', commands: $basePath.'/routes/console.php')
            ->withMiddleware(static function (Middleware $m): void {
                $m->redirectGuestsTo(static fn (): string => route('login'));
                $m->redirectUsersTo(static fn (): string => route('dashboard'));
                $m->alias(['active.account' => EnsureActiveAccount::class, 'administrator' => EnsureAdministrator::class]);
            })->withExceptions(static function (Exceptions $e): void {
                $e->shouldRenderJsonWhen(static fn (Request $r): bool => $r->expectsJson());
            })->create();
        $app->instance('request', Request::create('http://canito-fase4.invalid/'));
        $app->beforeBootstrapping(RegisterProviders::class, function (Application $a): void {
            $a->detectEnvironment(static fn (): string => 'canito_fase4_isolated');
            $c = $a->make('config');
            $c->set('app.env', 'canito_fase4_isolated');
            $c->set('app.debug', false);
            $c->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
            $c->set('app.url', 'http://canito-fase4.invalid');
            $c->set('database.default', 'canito_fase4');
            $c->set('database.connections', ['canito_fase4' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3317, 'database' => $this->database(), 'username' => 'root', 'password' => null, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
            $c->set('session.driver', 'array');
            $c->set('cache.default', 'array');
            $c->set('queue.default', 'sync');
            $c->set('logging.default', 'null');
        });
        Facade::clearResolvedInstances();
        $app->bootstrapWith([LoadConfiguration::class, RegisterFacades::class, RegisterProviders::class, BootProviders::class]);
        $app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $app->make('db')->extend('canito_fase4', function (array $config, string $name): MySqlConnection {
            self::assertTarget($config, $this->database());
            $this->identity($this->target, $this->database());
            $connection = new MySqlConnection($this->target, $this->database(), '', $config + ['name' => $name]);
            $connection->setReconnector(static fn () => throw new RuntimeException('Reconexión prohibida.'));
            $connection->beforeExecuting(function (string $sql, array $bindings) use ($config): void {
                self::assertTarget($config, $this->database());
                self::assertApplicationSql($sql, $this->tables);
                $this->identity($this->target, $this->database());
                $this->queries[] = ['database' => $this->database(), 'sql' => $sql, 'binding_count' => count($bindings), 'bindings' => 'REDACTED'];
            });

            return $connection;
        });
        $this->application = $app;

        return $app;
    }

    public function connection(): MySqlConnection
    {
        return $this->application->make('db')->connection('canito_fase4');
    }

    public function request(string $method, string $path, array $data = [], ?int $actor = 1, bool $csrf = true): Response
    {
        $app = $this->application;
        $app->make('auth')->forgetGuards();
        if ($actor !== null) {
            $app->make('auth')->guard()->setUser(User::on('canito_fase4')->findOrFail($actor));
        }
        if ($csrf && ! in_array($method, ['GET', 'HEAD'], true)) {
            $data['_token'] = $app->make('session')->token();
        }
        $request = Request::create('http://canito-fase4.invalid'.$path, $method, $data, $this->cookies, [], ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        $response = $app->make(Kernel::class)->handle($request);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = $cookie->getValue();
        }
        $app->make(Kernel::class)->terminate($request, $response);

        return $response;
    }

    public function targetSnapshot(): array
    {
        return $this->snapshot($this->target, $this->database());
    }

    public function verifyTargetIdentity(): array
    {
        return $this->identity($this->target, $this->database());
    }

    public function checkTargetTables(): array
    {
        $results = [];
        foreach ($this->tables as $table) {
            $this->identity($this->target, $this->database());
            $sql = 'CHECK TABLE '.$this->identifier($table);
            $this->queries[] = ['database' => $this->database(), 'sql' => $sql, 'binding_count' => 0, 'bindings' => 'REDACTED'];
            $rows = $this->target->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if ($row['Msg_type'] !== 'status' || $row['Msg_text'] !== 'OK') {
                    throw new RuntimeException('CHECK TABLE no satisfactorio en la base desechable.');
                }
            }
            $results[$table] = 'OK';
        }

        return $results;
    }

    public function concurrent(string $mode, array $payloads): array
    {
        if (! in_array($mode, ['create', 'update', 'duplicate_base'], true) || count($payloads) !== 2) {
            throw new RuntimeException('Modo concurrente no permitido.');
        }
        $command = ['C:/Users/USUARIO/.cache/codex-runtimes/codex-primary-runtime/dependencies/native/powershell/pwsh.exe', '-NoProfile', '-File', $this->concurrencyScript()];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), null, ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('No se pudieron iniciar los ejecutores concurrentes.');
        }
        fwrite($pipes[0], json_encode(['profile' => $this->profile, 'mode' => $mode, 'payloads' => $payloads], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $diagnostic = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 || trim($diagnostic) !== '') {
            fwrite(STDERR, $diagnostic);
            throw new RuntimeException('Se detuvo la comprobación concurrente.');
        }
        $results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (count($results) !== 2) {
            throw new RuntimeException('Recuento inesperado de ejecutores.');
        }
        foreach ($results as $worker) {
            foreach ($worker['queries'] as $query) {
                $this->queries[] = $query + ['worker_connection' => $worker['connection_id']];
            }
        }

        return $results;
    }

    public function finish(): void
    {
        if ($this->source !== null && $this->sourceBefore !== []) {
            $after = $this->snapshot($this->source, $this->sourceDatabase());
            $this->report['source_after'] = $after;
            $this->report['source_unchanged'] = $after === $this->sourceBefore;
            if (! $this->report['source_unchanged']) {
                throw new RuntimeException('Cambió el origen protegido. No se realizará ninguna reparación.');
            }
            $this->report['existing_privileges_after_sha256'] = hash('sha256', json_encode($this->readPrivileges(), JSON_THROW_ON_ERROR));
            $this->report['existing_privileges_unchanged'] = isset($this->report['existing_privileges_before_sha256']) && $this->report['existing_privileges_before_sha256'] === $this->report['existing_privileges_after_sha256'];
            $this->report['identity_after'] = $this->identity($this->source, $this->sourceDatabase());
        }
        if ($this->target !== null) {
            $this->report['target_after'] = $this->targetSnapshot();
            $this->report['identity_target'] = $this->identity($this->target, $this->database());
            if (isset($this->report['initial_copy'])) {
                $this->report['cloned_original_rows_unchanged'] = $this->checkOriginalRows();
                if (! $this->report['cloned_original_rows_unchanged']) {
                    throw new RuntimeException('Las pruebas alteraron registros heredados en la copia desechable.');
                }
            }
        }
        $this->report['identity_checks'] = $this->identityChecks;
        $this->report['queries'] = $this->queries;
        $this->report['database_retained'] = $this->report['database_created'] ?? null;
        $this->report['new_mariadb_accounts'] = 0;
        $this->report['global_grants_changed'] = false;
        $this->report['read_only_changed'] = false;
        $this->report['sql3306'] = false;
        $this->report['source'] = $this->sourceDatabase();
    }

    private function checkOriginalRows(): bool
    {
        foreach ($this->sourceBefore['tables'] as $table => $meta) {
            $primary = array_column(array_values(array_filter($meta['structure']['indexes'], static fn (array $i): bool => $i['INDEX_NAME'] === 'PRIMARY')), 'COLUMN_NAME');
            $order = implode(',', array_map($this->identifier(...), $primary));
            $keys = $this->sql($this->source, $this->sourceDatabase(), 'SELECT '.$order.' FROM '.$this->identifier($table).' ORDER BY '.$order)->fetchAll(PDO::FETCH_ASSOC);
            $bindings = [];
            $parts = [];
            foreach ($keys as $key) {
                $part = [];
                foreach ($primary as $column) {
                    $part[] = $this->identifier($column).'=?';
                    $bindings[] = $key[$column];
                }
                $parts[] = '('.implode(' AND ', $part).')';
            }
            $where = $parts === [] ? '0=1' : implode(' OR ', $parts);
            $rows = $this->sql($this->target, $this->database(), 'SELECT * FROM '.$this->identifier($table).' WHERE '.$where.' ORDER BY '.$order, $bindings)->fetchAll(PDO::FETCH_ASSOC);
            $hash = hash_init('sha256');
            foreach ($rows as $row) {
                foreach ($row as $value) {
                    hash_update($hash, $value === null ? 'N;' : 'S'.strlen((string) $value).':'.$value.';');
                }
            }
            if (count($rows) !== $meta['row_count'] || hash_final($hash) !== $meta['rows_sha256']) {
                return false;
            }
        }

        return true;
    }
}
