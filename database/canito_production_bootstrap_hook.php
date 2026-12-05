<?php

use App\Support\CanitoProductionApplicationProfile;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

/**
 * TEMPLATE ONLY: not loaded by the application.
 * After explicit approval, retain Application::configure(...)->create() in $app,
 * invoke this callback with $app and return $app from bootstrap/app.php.
 * Do not copy this entire file over bootstrap/app.php.
 */
return static function (Application $app): void {
    $app->beforeBootstrapping(
        RegisterProviders::class,
        static function (Application $application): void {
            CanitoProductionApplicationProfile::install($application);
        },
    );
};
