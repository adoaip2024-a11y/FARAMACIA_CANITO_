<?php

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdministrator;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        $middleware->alias([
            'active.account' => EnsureActiveAccount::class,
            'administrator' => EnsureAdministrator::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

if (PHP_SAPI === 'cli' && defined('PHPUNIT_COMPOSER_INSTALL')) {
    $app->beforeBootstrapping(
        RegisterProviders::class,
        static function (Application $application): void {
            if (! $application->environment('testing')
                || $application->make('config')->get('database.default') !== 'sqlite'
                || $application->make('config')->get('database.connections.sqlite.database') !== ':memory:') {
                throw new RuntimeException('Las pruebas deben utilizar exclusivamente SQLite en memoria.');
            }
        },
    );
} else {
    $configureCanitoConnection = require dirname(__DIR__).'/database/canito_production_bootstrap_hook.php';
    $configureCanitoConnection($app);
}

return $app;
