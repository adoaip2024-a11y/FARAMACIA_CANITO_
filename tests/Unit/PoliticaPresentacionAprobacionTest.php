<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionAlmacenService;
use App\Services\PoliticaPresentacionAprobacionService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Las aprobaciones se guardan en un archivo de datos que la política real lee en cada petición, sin tocar la base de datos. */
class PoliticaPresentacionAprobacionTest extends TestCase
{
    private const IDENTIDAD = ['host' => '127.0.0.1', 'port' => 3317, 'database' => 'politica_offline', 'server_id' => 3317];

    private MySqlConnection $connection;

    private string $directorio;

    private PoliticaPresentacionAlmacenService $almacen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = Mockery::mock(MySqlConnection::class.'[selectOne]', [
            static fn () => throw new LogicException('No se permite abrir PDO en la política offline.'),
            'politica_offline', '', ['name' => 'sqlite', 'host' => '127.0.0.1', 'port' => 3317],
        ]);
        $this->connection->shouldReceive('selectOne')
            ->with('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor')
            ->andReturn((object) ['base' => 'politica_offline', 'puerto' => 3317, 'servidor' => 3317])->byDefault();
        DB::purge('sqlite');
        DB::extend('sqlite', fn (): MySqlConnection => $this->connection);
        $this->directorio = sys_get_temp_dir().'/politica-'.bin2hex(random_bytes(6));
        $this->almacen = new PoliticaPresentacionAlmacenService($this->app['config'], $this->directorio.'/privado/politica-presentaciones.json');
        $this->app->instance(PoliticaPresentacionAlmacenService::class, $this->almacen);
        config(['presentaciones' => ['version' => '1.0.0', 'entornos' => []]]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directorio.'/privado/*') ?: [] as $archivo) {
            unlink($archivo);
        }
        @rmdir($this->directorio.'/privado');
        @rmdir($this->directorio);
        parent::tearDown();
    }

    public function test_saved_approvals_read_back_identically_and_the_real_policy_accepts_them_at_once(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $regla = $servicio->reglaProducto($producto, $base, 'vial', [
            720 => $servicio->reglaPresentacion($unidad, ['venta', 'compra']),
            710 => $servicio->reglaPresentacion($base, ['venta']),
        ]);
        $politicaReal = $this->app->make(PoliticaPresentacionService::class);
        $this->assertNull($politicaReal->clasificacion($producto, $unidad, $base));

        $guardada = $this->almacen->guardar(fn (array $vigente): array => $servicio->aplicar($vigente, self::IDENTIDAD, [700 => $regla]));

        $this->assertSame('1.0.1', $guardada['version']);
        $this->assertTrue($this->almacen->enArchivo());
        $this->assertSame($guardada, json_decode((string) file_get_contents($this->almacen->ruta()), true));
        $this->assertSame($guardada, $this->almacen->leer());
        $this->assertSame(['compra', 'venta'], $guardada['entornos'][0]['productos'][700]['presentaciones'][720]['operaciones']);
        $this->assertSame([710, 720], array_keys($guardada['entornos'][0]['productos'][700]['presentaciones']));
        $this->assertSame([], glob($this->directorio.'/privado/*.tmp'));
        $this->assertSame(['version' => '1.0.1', 'tipo_envase_primario' => 'vial', 'operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true],
            $politicaReal->clasificacion($producto, $unidad, $base));
        $this->assertSame(['version' => '1.0.1', 'tipo_envase_primario' => 'vial', 'operaciones' => ['venta'], 'permite_fraccionamiento' => false],
            $politicaReal->clasificacion($producto, $base, $base));
    }

    public function test_until_the_first_approval_the_configuration_is_used_and_kept(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $configurada = ['version' => '1.0.2', 'entornos' => [self::IDENTIDAD + ['productos' => [
            700 => $servicio->reglaProducto($producto, $base, 'vial', [710 => $servicio->reglaPresentacion($base, ['venta'])]),
        ]]]];
        config(['presentaciones' => $configurada]);

        $this->assertFalse($this->almacen->enArchivo());
        $this->assertSame($configurada, $this->almacen->leer());
        $this->assertSame(['venta'], $this->app->make(PoliticaPresentacionService::class)->clasificacion($producto, $base, $base)['operaciones']);

        $guardada = $this->almacen->guardar($servicio->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra']));
        $this->assertSame('1.0.3', $guardada['version']);
        $this->assertSame([710, 720], array_keys($guardada['entornos'][0]['productos'][700]['presentaciones']));
        $this->assertSame($configurada['entornos'][0]['productos'][700]['presentaciones'][710], $guardada['entornos'][0]['productos'][700]['presentaciones'][710]);

        config(['presentaciones' => ['version' => '9.9.9', 'entornos' => []]]);
        $this->assertSame($guardada, $this->almacen->leer());

        config(['presentaciones' => ['version' => 'uno', 'entornos' => []]]);
        $this->assertSame(['version' => '0.0.0', 'entornos' => []], (new PoliticaPresentacionAlmacenService($this->app['config'], $this->directorio.'/no-existe.json'))->leer());
    }

    public function test_the_version_only_changes_when_the_approvals_change(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $cambio = $servicio->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra']);
        $this->assertSame('1.0.1', $this->almacen->guardar($cambio)['version']);
        $antes = hash_file('sha256', $this->almacen->ruta());

        $this->assertSame('1.0.1', $this->almacen->guardar($cambio)['version']);
        $this->assertSame($antes, hash_file('sha256', $this->almacen->ruta()));

        $this->assertSame('1.0.2', $this->almacen->guardar($servicio->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra', 'venta']))['version']);
        $this->assertSame('1.0.3', $this->almacen->guardar($servicio->cambioPresentacion($producto, $base, $unidad, 'frasco', ['compra', 'venta']))['version']);
        $this->assertSame('frasco', $this->almacen->leer()['entornos'][0]['productos'][700]['tipo_envase_primario']);
    }

    public function test_a_damaged_file_approves_nothing_and_is_never_overwritten(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        mkdir($this->directorio.'/privado', 0775, true);
        file_put_contents($this->almacen->ruta(), '{"version": "uno", "entornos": []}');
        Log::shouldReceive('error')->once()->with('El archivo de aprobaciones de presentaciones no es válido; ninguna presentación queda aprobada.');
        config(['presentaciones' => ['version' => '1.0.0', 'entornos' => [self::IDENTIDAD + ['productos' => [
            700 => $this->servicio()->reglaProducto($producto, $base, 'vial', [710 => $this->servicio()->reglaPresentacion($base, ['venta'])]),
        ]]]]]);

        $this->assertSame(['version' => '0.0.0', 'entornos' => []], $this->almacen->leer());

        try {
            $this->almacen->guardar($this->servicio()->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra']));
            $this->fail('Se sobrescribió un archivo dañado.');
        } catch (ValidationException $error) {
            $this->assertSame(['politica' => ['El archivo de aprobaciones está dañado. Restáuralo antes de aprobar presentaciones.']], $error->errors());
        }
        $this->assertSame('{"version": "uno", "entornos": []}', file_get_contents($this->almacen->ruta()));
    }

    public function test_a_change_with_the_wrong_shape_is_refused_before_writing(): void
    {
        foreach ([
            static fn (array $vigente): array => ['version' => '1.0.0', 'entornos' => ['a' => []]],
            static fn (array $vigente): array => ['version' => '1.0', 'entornos' => []],
        ] as $cambio) {
            try {
                $this->almacen->guardar($cambio);
                $this->fail('Se guardó una política sin el formato esperado.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('politica', $error->errors());
            }
        }
        $this->assertFalse($this->almacen->enArchivo());
    }

    public function test_a_simulation_is_visible_only_while_it_runs(): void
    {
        $simulada = ['version' => '7.0.0', 'entornos' => []];

        $this->assertSame('7.0.0', $this->almacen->simular(static fn (): array => $simulada, fn (): string => $this->almacen->leer()['version']));
        $this->assertSame('1.0.0', $this->almacen->leer()['version']);

        try {
            $this->almacen->simular(static fn (): array => $simulada, static fn () => throw new RuntimeException('falla'));
        } catch (RuntimeException) {
        }
        $this->assertSame('1.0.0', $this->almacen->leer()['version']);
        $this->assertSame('1.0.1', $this->almacen->simular(static fn (): array => $simulada,
            fn (): string => $this->almacen->guardar(static fn (array $vigente): array => ['version' => $vigente['version'], 'entornos' => [['x' => 1]]])['version']));
        $this->assertSame([['x' => 1]], $this->almacen->leer()['entornos']);
    }

    public function test_other_environments_are_kept_and_only_this_installation_is_replaced(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $otro = ['host' => '10.0.0.5', 'port' => 3306, 'database' => 'farmacia', 'server_id' => 9, 'productos' => [1 => ['x' => 1]]];
        $anterior = ['version' => '2.4.9', 'entornos' => [$otro, self::IDENTIDAD + ['productos' => [5 => ['viejo' => true]]]]];
        $nuevo = [700 => $servicio->reglaProducto($producto, $base, 'vial', [720 => $servicio->reglaPresentacion($unidad, ['compra'])])];

        $politica = $servicio->aplicar($anterior, self::IDENTIDAD, $nuevo);
        $this->assertSame('2.4.9', $politica['version']);
        $this->assertSame([$otro, self::IDENTIDAD + ['productos' => [5 => ['viejo' => true]] + $nuevo]], $politica['entornos']);
        $this->assertSame([$otro], $servicio->aplicar($anterior, self::IDENTIDAD, [5 => null])['entornos']);
        $this->assertSame([$otro, self::IDENTIDAD + ['productos' => $nuevo]],
            $servicio->aplicar(['version' => '1.0.0', 'entornos' => [$otro]], self::IDENTIDAD, $nuevo)['entornos']);
    }

    public function test_approving_a_presentation_keeps_the_others_of_the_product_unless_its_base_changed(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $previa = self::IDENTIDAD + ['productos' => [700 => $servicio->reglaProducto($producto, $base, 'tableta', [
            710 => $servicio->reglaPresentacion($base, ['venta']),
        ])]];

        $politica = $servicio->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra'])(['version' => '1.0.0', 'entornos' => [$previa]]);
        $this->assertSame([710 => $previa['productos'][700]['presentaciones'][710], 720 => $servicio->reglaPresentacion($unidad, ['compra'])],
            $politica['entornos'][0]['productos'][700]['presentaciones']);
        $this->assertSame('vial', $politica['entornos'][0]['productos'][700]['tipo_envase_primario']);

        $previa['productos'][700]['id_forma_farmaceutica'] = 801;
        $politica = $servicio->cambioPresentacion($producto, $base, $unidad, 'vial', [])(['version' => '1.0.0', 'entornos' => [$previa]]);
        $this->assertSame([720], array_keys($politica['entornos'][0]['productos'][700]['presentaciones']));
        $this->assertSame([], $politica['entornos'][0]['productos'][700]['presentaciones'][720]['operaciones']);
    }

    public function test_identity_comes_from_the_server_and_a_mismatch_is_refused(): void
    {
        $this->assertSame(self::IDENTIDAD, $this->servicio()->identidad());

        [$producto, $unidad, $base] = $this->modelos();
        $this->connection->shouldReceive('selectOne')
            ->with('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor')
            ->andReturn((object) ['base' => 'otra_base', 'puerto' => 3317, 'servidor' => 3317]);
        $this->expectException(RuntimeException::class);
        $this->servicio()->cambioPresentacion($producto, $base, $unidad, 'vial', ['compra']);
    }

    public function test_rules_without_an_admitted_package_or_operation_are_refused(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        foreach ([
            fn (): mixed => $servicio->reglaPresentacion($unidad, ['inyeccion']),
            fn (): mixed => $servicio->reglaProducto($producto, $base, 'deducido del nombre', [720 => []]),
            fn (): mixed => $servicio->reglaProducto($producto, $base, 'vial', []),
            fn (): mixed => $servicio->reglaProducto($producto, $unidad, 'vial', [720 => []]),
            fn (): mixed => $servicio->cambioPresentacion($producto, $base, $unidad, 'caja', ['compra']),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Se aceptó una regla inválida.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFalse($this->almacen->enArchivo());
    }

    private function servicio(): PoliticaPresentacionAprobacionService
    {
        return $this->app->make(PoliticaPresentacionAprobacionService::class);
    }

    /** @return array{Producto, UnidadComercial, UnidadComercial} */
    private function modelos(): array
    {
        return [
            (new Producto)->newFromBuilder(['id_producto' => 700, 'id_forma_farmaceutica' => 800]),
            (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 720, 'id_producto' => 700, 'es_unidad_base' => 0, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 710]),
            (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 710, 'id_producto' => 700, 'es_unidad_base' => 1, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null]),
        ];
    }
}
