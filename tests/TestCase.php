<?php

namespace Tests;

use App\Services\PoliticaPresentacionAlmacenService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // Las pruebas nunca leen las aprobaciones reales de la instalación: usan config('presentaciones').
        $this->app->instance(PoliticaPresentacionAlmacenService::class, new PoliticaPresentacionAlmacenService(
            $this->app['config'], sys_get_temp_dir().'/canito-pruebas-sin-aprobaciones/'.bin2hex(random_bytes(6)).'.json',
        ));
    }
}
