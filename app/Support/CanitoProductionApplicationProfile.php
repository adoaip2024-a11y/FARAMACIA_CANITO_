<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;

/** Installs the single application connection from credentials outside the web root. */
final class CanitoProductionApplicationProfile
{
    public const FILE = 'D:/respaldos_canito/produccion/secretos/aplicacion.json';

    public const CACHE_FILE = 'D:/respaldos_canito/produccion/secretos/config.production.php';

    /** @return array<string, mixed> */
    public static function connection(#[\SensitiveParameter] array $profile): array
    {
        if (array_keys($profile) !== ['username', 'password']
            || $profile['username'] !== 'canito_app_farmacia'
            || ! is_string($profile['password']) || $profile['password'] === '') {
            throw new RuntimeException('Perfil privado de aplicación inválido.');
        }

        return [
            'driver' => 'mysql', 'url' => null, 'host' => '127.0.0.1', 'port' => 3306,
            'database' => 'farmacia', 'username' => $profile['username'], 'password' => $profile['password'],
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null,
            'options' => [PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::ATTR_TIMEOUT => 5],
        ];
    }

    public static function install(Application $app): void
    {
        if (PHP_SAPI === 'cli' && in_array(getenv('CANITO_EXECUTION_MODE'), ['PRODUCTION', 'REHEARSAL'], true)) {
            return;
        }
        if ($app->configurationIsCached()) {
            $cacheFile = realpath($app->getCachedConfigPath());
            $approvedCache = realpath(self::CACHE_FILE);
            if ($cacheFile === false || $approvedCache === false
                || CanitoProduction::path($cacheFile) !== CanitoProduction::path($approvedCache)) {
                throw new RuntimeException('La caché de aplicación debe permanecer en el directorio privado aprobado.');
            }
        }
        if (! is_file(self::FILE)
            || ($app->resolved('db') && $app->make('db')->getConnections() !== [])) {
            throw new RuntimeException('Perfil de aplicación ausente o conexiones anticipadas.');
        }
        $profile = json_decode((string) file_get_contents(self::FILE), true, 4, JSON_THROW_ON_ERROR);
        $app->make('config')->set([
            'database.default' => 'canito_application',
            'database.connections' => ['canito_application' => self::connection($profile)],
        ]);
        unset($profile);
    }
}
