<?php

use App\Models\User;
use App\Support\CanitoProduction;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

$phase = 'INPUT';
try {
    CanitoProduction::assertPhp();
    $input = json_decode((string) fgets(STDIN, 32768), true, 4, JSON_THROW_ON_ERROR);
    if (! is_string($input['password'] ?? null) || $input['password'] === '') {
        throw new RuntimeException('Falta la contraseña actual introducida localmente.');
    }
    putenv('CANITO_EXECUTION_MODE');
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (config('app.env') !== 'production' || config('app.debug') !== false || config('hashing.rehash_on_login') !== false
        || config('database.default') !== 'canito_application' || array_keys(config('database.connections')) !== ['canito_application']) {
        throw new RuntimeException('Perfil de activación incorrecto.');
    }
    $connection = $app->make('db')->connection();
    $connection->beforeExecuting(static function (string $sql): void {
        if (preg_match('/\A\s*SELECT\b/i', $sql) !== 1) {
            throw new RuntimeException('El comprobador CLI solo puede leer.');
        }
    });
    $identity = (array) $connection->selectOne(CanitoProduction::IDENTITY_SQL);
    if ($identity['account'] !== 'canito_app_farmacia@127.0.0.1' || $identity['db'] !== 'farmacia'
        || (int) $identity['port'] !== 3306 || (int) $identity['server_id'] !== 1
        || $identity['version'] !== '10.11.16-MariaDB' || CanitoProduction::path($identity['datadir']) !== 'd:/xampp/mysql/data') {
        throw new RuntimeException('Identidad de aplicación incorrecta.');
    }
    $phase = 'CURRENT_ADMIN_PASSWORD';
    $user = User::with(['empleado', 'rol'])->findOrFail(1);
    $originalHash = $user->getAuthPassword();
    if (! $user->isActive() || ! $user->isAdministrator() || ! Hash::check($input['password'], $originalHash)) {
        throw new RuntimeException('El administrador o su contraseña actual no han sido verificados.');
    }
    fwrite(STDOUT, "ADMIN_PASSWORD_VERIFIED\n");
    fflush(STDOUT);
    stream_set_timeout(STDIN, 120);
    if (trim((string) fgets(STDIN)) !== 'OPENING_VERIFIED') {
        throw new RuntimeException('No se autorizó la continuación HTTP del comprobador.');
    }
    $phase = 'HTTP_LOGIN';
    $client = new Client(['base_uri' => 'http://localhost/farmacia/public/', 'cookies' => new CookieJar,
        'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 5, 'timeout' => 20, 'proxy' => '']);
    $token = static function (string $html): string {
        if (preg_match('/name="_token"[^>]*value="([^"]+)"/', $html, $matches) !== 1) {
            throw new RuntimeException('No se encontró el token CSRF del formulario.');
        }

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };
    $login = $client->get('login');
    if ($login->getStatusCode() !== 200) {
        throw new RuntimeException('Login no disponible por Apache.');
    }
    $loginToken = $token((string) $login->getBody());
    $invalidCsrf = $client->post('login', ['form_params' => ['login' => $user->login]]);
    if ($invalidCsrf->getStatusCode() !== 419) {
        throw new RuntimeException('Protección CSRF inesperada.');
    }
    $authenticated = $client->post('login', ['form_params' => ['_token' => $loginToken, 'login' => $user->login, 'password' => $input['password']]]);
    unset($input);
    $location = $authenticated->getHeaderLine('Location');
    if ($authenticated->getStatusCode() !== 302 || ! str_ends_with($location, '/dashboard')) {
        throw new RuntimeException('El inicio de sesión HTTP no terminó en el dashboard.');
    }
    $phase = 'HTTP_MODULES';
    $pages = [];
    $dashboard = '';
    foreach (['dashboard', 'catalogo/productos', 'catalogo/productos/nuevo', 'compras/proveedores', 'compras/proveedores/nuevo',
        'compras', 'compras/nueva', 'inventario', 'inventario/movimientos', 'ventas', 'ventas/nueva'] as $path) {
        $response = $client->get($path);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Una pantalla administrativa no respondió HTTP 200.');
        }
        $pages[$path] = $response->getStatusCode();
        if ($path === 'dashboard') {
            $dashboard = (string) $response->getBody();
        }
    }
    $phase = 'HTTP_LOGOUT';
    $logout = $client->post('logout', ['form_params' => ['_token' => $token($dashboard)]]);
    if ($logout->getStatusCode() !== 302 || ! str_ends_with($logout->getHeaderLine('Location'), '/login')) {
        throw new RuntimeException('El cierre de sesión no terminó en login.');
    }
    $anonymous = $client->get('dashboard');
    if ($anonymous->getStatusCode() !== 302 || ! str_ends_with($anonymous->getHeaderLine('Location'), '/login')
        || ! hash_equals($originalHash, User::findOrFail(1)->getAuthPassword())) {
        throw new RuntimeException('La sesión o el hash final no corresponden a lo esperado.');
    }
    echo json_encode(['status' => 'PRODUCTION_HTTP_AUTH_AND_MODULES_OK', 'administrator_id' => 1,
        'current_password_verified' => true, 'password_hash_unchanged' => true, 'http_login' => 302, 'http_logout' => 302,
        'csrf_rejected' => 419, 'anonymous_dashboard' => 302, 'screens' => $pages,
        'database_account' => $identity['account'], 'production_business_writes' => 0], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'HTTP_ACTIVATION_STOPPED phase='.$phase.' class='.$exception::class.' source='.basename($exception->getFile()).' line='.$exception->getLine().PHP_EOL);
    exit(1);
} finally {
    unset($input, $originalHash, $user);
}
