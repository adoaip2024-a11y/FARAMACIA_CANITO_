<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CanitoProductionActivationTest extends TestCase
{
    #[TestWith(['uncached', true])]
    #[TestWith(['private_cache', true])]
    #[TestWith(['windows_cache_path', true])]
    #[TestWith(['relative_private_cache', true])]
    #[TestWith(['public_cache', false])]
    #[TestWith(['other_private_cache', false])]
    #[TestWith(['missing_profile', false])]
    #[TestWith(['root_profile', false])]
    #[TestWith(['early_connection', false])]
    public function test_application_overlay_remains_exclusive_with_or_without_cache(string $mode, bool $accepted): void
    {
        $script = <<<'PHP'
namespace App\Support {
    function realpath(string $path): string|false {
        if (in_array($path, [CanitoProductionApplicationProfile::CACHE_FILE,
            'd:\\RESPALDOS_CANITO\\PRODUCCION\\SECRETOS\\config.production.php',
            getcwd().'/../../../respaldos_canito/produccion/secretos/config.production.php'], true)) {
            return CanitoProductionApplicationProfile::CACHE_FILE;
        }

        return \realpath($path);
    }
    function is_file(string $path): bool {
        return $path === CanitoProductionApplicationProfile::FILE
            ? $GLOBALS['mode'] !== 'missing_profile' : \is_file($path);
    }
    function file_get_contents(string $path): string|false {
        return $path === CanitoProductionApplicationProfile::FILE
            ? json_encode(['username' => $GLOBALS['mode'] === 'root_profile' ? 'root' : 'canito_app_farmacia', 'password' => 'offline-only'])
            : \file_get_contents($path);
    }
}
namespace {
    require 'vendor/autoload.php';
    putenv('CANITO_EXECUTION_MODE');
    $GLOBALS['mode'] = $argv[1];
    $app = new class(getcwd()) extends \Illuminate\Foundation\Application {
        public bool $cached = false;
        public string $cacheFile = '';
        public function configurationIsCached(): bool { return $this->cached; }
        public function getCachedConfigPath(): string { return $this->cacheFile; }
    };
    $app->cached = $argv[1] !== 'uncached';
    $app->cacheFile = match ($argv[1]) {
        'public_cache' => getcwd().'/bootstrap/cache/config.php',
        'other_private_cache' => 'D:/respaldos_canito/produccion/secretos/other.php',
        'windows_cache_path' => 'd:\\RESPALDOS_CANITO\\PRODUCCION\\SECRETOS\\config.production.php',
        'relative_private_cache' => getcwd().'/../../../respaldos_canito/produccion/secretos/config.production.php',
        default => \App\Support\CanitoProductionApplicationProfile::CACHE_FILE,
    };
    $app->instance('config', new \Illuminate\Config\Repository([
        'database' => ['default' => 'mysql', 'connections' => ['mysql' => ['username' => 'root'], 'extra' => ['port' => 3317]]],
    ]));
    if ($argv[1] === 'early_connection') {
        $app->instance('db', new class {
            public function getConnections(): array { return ['unexpected' => new \stdClass]; }
        });
    }
    try {
        \App\Support\CanitoProductionApplicationProfile::install($app);
    } catch (\RuntimeException) {
        echo 'REJECTED';
        exit;
    }
    $database = $app->make('config')->get('database');
    if ($database['default'] !== 'canito_application' || array_keys($database['connections']) !== ['canito_application']) {
        throw new \RuntimeException('Se conservaron conexiones alternativas.');
    }
    $connection = $database['connections']['canito_application'];
    if ($connection['host'] !== '127.0.0.1' || $connection['port'] !== 3306 || $connection['database'] !== 'farmacia'
        || $connection['username'] !== 'canito_app_farmacia' || $connection['url'] !== null || $connection['unix_socket'] !== '') {
        throw new \RuntimeException('Identidad de conexión incorrecta.');
    }
    echo 'EXCLUSIVE_PROFILE_OK';
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, '--', $mode], base_path());
        $process->mustRun();
        $this->assertSame($accepted ? 'EXCLUSIVE_PROFILE_OK' : 'REJECTED', $process->getOutput());
    }

    public function test_activation_preserves_existing_hashes_and_keeps_secure_hashing_defaults(): void
    {
        $this->assertFalse(config('hashing.rehash_on_login'));
        $this->assertSame('bcrypt', config('hashing.driver'));
        $this->assertTrue(config('hashing.bcrypt.verify'));
    }
}
