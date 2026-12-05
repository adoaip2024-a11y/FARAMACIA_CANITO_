<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Foundation\Application;
use RuntimeException;

class CanitoFase9Database extends CanitoFase8Database
{
    private array $phase7Before = [];

    private ?string $administratorPassword;

    private array $closureBaseline = [];

    public function openReadOnlyClosure(array $baseline): void
    {
        if (($baseline['database_retained'] ?? null) !== $this->database() || ($baseline['phase'] ?? null) !== 9
            || ($baseline['active_case'] ?? null) !== 'navegacion_seguridad_y_capturas_html_reales'
            || ($baseline['failure']['class'] ?? null) !== 'PHPUnit\\Framework\\ExpectationFailedException'
            || ($baseline['failure']['assertion'] ?? null) !== 'Failed asserting that 200 is identical to 401.') {
            throw new RuntimeException('El cierre solo admite el falso positivo de sesión documentado.');
        }
        $this->closureBaseline = $baseline;
        $this->verifyPreservedClosure();
        $this->bootApplication();
        $current = $this->targetSnapshot();
        foreach ($baseline['target_after']['tables'] as $table => $meta) {
            if ($meta['rows_sha256'] !== $current['tables'][$table]['rows_sha256'] || $meta['structure_sha256'] !== $current['tables'][$table]['structure_sha256']) {
                throw new RuntimeException('La base cambió después del intento anterior.');
            }
        }
        $this->report = $baseline;
        $this->report['prior_failure'] = $baseline['failure'];
        unset($this->report['failure']);
        $this->report['cases'] = array_values(array_filter($baseline['cases'], static fn (array $c): bool => $c['status'] === 'PASSED'));
        $this->report['status'] = 'VERIFYING_READ_ONLY_CLOSURE';
    }

    private function verifyPreservedClosure(): void
    {
        foreach ([self::SOURCE => 'other_preserved_before', self::PHASE4_COPY => 'phase4_preserved_before', self::PHASE5_COPY => 'phase5_preserved_before',
            self::PHASE6_COPY => 'phase6_preserved_before', self::PHASE7_COPY => 'phase7_preserved_before', self::PHASE8_COPY => 'source_before'] as $database => $key) {
            if ($this->snapshotPreservedDatabase($database) !== $this->closureBaseline[$key]) {
                throw new RuntimeException('Cambió una copia conservada.');
            }
        }
    }

    protected function assertScopedSql(string $sql, array $tables): void
    {
        if ($this->closureBaseline !== []) {
            self::assertReadOnlyClosureSql($sql);
        }
        parent::assertScopedSql($sql, $tables);
    }

    public static function assertReadOnlyClosureSql(string $sql): void
    {
        if (preg_match('/\A\s*select\b/i', $sql) !== 1) {
            throw new RuntimeException('El cierre prohíbe toda escritura SQL.');
        }
    }

    public function __construct(#[\SensitiveParameter] array $profile)
    {
        $this->administratorPassword = $profile['admin_password'] ?? null;
        unset($profile['admin_password']);
        parent::__construct($profile);
    }

    protected function sourceDatabase(): string
    {
        return self::PHASE8_COPY;
    }

    protected function expectedSourceRecords(): int
    {
        return 411;
    }

    protected function concurrencyScript(): string
    {
        return dirname(__DIR__, 2).'/database/canito_fase9_concurrency.ps1';
    }

    public function prepareCopy(): void
    {
        $this->phase7Before = $this->snapshotPreservedDatabase(self::PHASE7_COPY);
        if ($this->phase7Before['records'] !== 257 || $this->phase7Before['migrations'] !== 41 || count($this->phase7Before['tables']) !== 37) {
            throw new RuntimeException('La copia de fase 7 cambió; se detiene sin reparación.');
        }
        $this->report['phase7_preserved_before'] = $this->phase7Before;
        parent::prepareCopy();
        $this->report['phase'] = 9;
    }

    public function bootApplication(): Application
    {
        $app = parent::bootApplication();
        $app->instance(self::class, $this);
        $app->make('config')->set('hashing.rehash_on_login', false);
        $app->make('auth')->forgetGuards();

        return $app;
    }

    public function verifyAdministratorLogin(): array
    {
        if ($this->administratorPassword === null) {
            throw new RuntimeException('Falta la contraseña introducida en el diálogo local protegido.');
        }
        $user = User::findOrFail(1);
        $before = hash('sha256', $user->password);
        try {
            $response = $this->request('POST', '/login', ['login' => ' '.strtoupper($user->login).' ', 'password' => $this->administratorPassword], null);
            $authenticated = app('auth')->id();
        } finally {
            $this->administratorPassword = null;
        }

        return ['http_status' => $response->getStatusCode(), 'id_usuario' => (string) $authenticated,
            'hash_unchanged' => hash_equals($before, hash('sha256', User::findOrFail(1)->password)), 'active' => $user->isActive(),
            'administrator' => $user->isAdministrator(), 'rehash_disabled_only_in_private_test' => true];
    }

    public static function redactEvidenceHtml(string $html): string
    {
        $html = preg_replace('/(<input[^>]*name="_token"[^>]*value=")[^"]*(")/i', '$1REDACTED$2', $html);

        return preg_replace('/(<meta[^>]*name="csrf-token"[^>]*content=")[^"]*(")/i', '$1REDACTED$2', $html);
    }

    public function savePage(string $name, string $path, ?int $actor = 1): void
    {
        if (preg_match('/\A[a-z0-9_]+\z/', $name) !== 1) {
            throw new RuntimeException('Nombre de captura no válido.');
        }
        $response = $this->request('GET', $path, [], $actor);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('No se pudo renderizar una pantalla de evidencia.');
        }
        $html = self::redactEvidenceHtml($response->getContent());
        $user = User::with('empleado')->findOrFail(1);
        $html = str_replace([e($user->login), e($user->empleado->fullName())], ['[usuario existente]', '[administrador existente]'], $html);
        $file = dirname(__DIR__, 2).'/output/fase9_'.$this->database().'_'.$name.'.html';
        $handle = fopen($file, 'x');
        if ($handle === false) {
            throw new RuntimeException('La evidencia ya existe; no se sobrescribe.');
        }
        fwrite($handle, $html);
        fclose($handle);
        $this->report['pages'][] = ['name' => $name, 'path' => $path, 'file' => $file, 'sha256' => hash_file('sha256', $file)];
    }

    public function finish(): void
    {
        $this->administratorPassword = null;
        if ($this->closureBaseline !== []) {
            $current = $this->targetSnapshot();
            foreach ($this->closureBaseline['target_after']['tables'] as $table => $meta) {
                if ($meta['rows_sha256'] !== $current['tables'][$table]['rows_sha256'] || $meta['structure_sha256'] !== $current['tables'][$table]['structure_sha256']) {
                    throw new RuntimeException('El cierre alteró la base.');
                }
            }
            $this->verifyPreservedClosure();
            $this->report['target_after'] = $current;
            $this->report['identity_target'] = $this->verifyTargetIdentity();
            $this->report['closure_queries'] = $this->queries;
            $this->report['closure_read_only'] = true;
            $this->report['closure_target_unchanged'] = true;

            return;
        }
        parent::finish();
        if ($this->phase7Before !== []) {
            $after = $this->snapshotPreservedDatabase(self::PHASE7_COPY);
            $this->report['phase7_preserved_after'] = $after;
            $this->report['phase7_preserved_unchanged'] = $after === $this->phase7Before;
            if (! $this->report['phase7_preserved_unchanged']) {
                throw new RuntimeException('Cambió la copia de fase 7.');
            }
        }
        $this->report['queries'] = $this->queries;
    }
}
