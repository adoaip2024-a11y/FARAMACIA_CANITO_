<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionArchivoService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** El archivo generado se lee exactamente igual y la política real lo acepta sin tocar la base de datos. */
class PoliticaPresentacionArchivoTest extends TestCase
{
    private const IDENTIDAD = ['host' => '127.0.0.1', 'port' => 3317, 'database' => 'politica_offline', 'server_id' => 3317];

    private MySqlConnection $connection;

    private string $directorio;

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
        mkdir($this->directorio);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directorio.'/*') ?: [] as $archivo) {
            unlink($archivo);
        }
        rmdir($this->directorio);
        parent::tearDown();
    }

    public function test_generated_file_reads_back_identically_and_the_real_policy_accepts_it(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $regla = $servicio->reglaProducto($producto, $base, 'vial', [
            720 => $servicio->reglaPresentacion($unidad, ['venta', 'compra']),
            710 => $servicio->reglaPresentacion($base, ['venta']),
        ]);
        $politica = $servicio->construir(['version' => '1.0.0', 'entornos' => []], $this->identidad(), [700 => $regla]);
        $servicio->escribir($politica, ['productos' => [700 => 'Ceftriaxona 1 g'], 'presentaciones' => [710 => 'Vial', 720 => 'Caja x10']]);

        $leida = require $this->directorio.'/presentaciones.php';
        $this->assertSame($politica, $leida);
        $this->assertSame('1.0.1', $leida['version']);
        $this->assertSame(['compra', 'venta'], $leida['entornos'][0]['productos'][700]['presentaciones'][720]['operaciones']);
        $this->assertSame([710, 720], array_keys($leida['entornos'][0]['productos'][700]['presentaciones']));
        $this->assertFileDoesNotExist($this->directorio.'/presentaciones.php.tmp');
        $codigo = (string) file_get_contents($this->directorio.'/presentaciones.php');
        $this->assertStringContainsString('// Ceftriaxona 1 g', $codigo);
        $this->assertStringContainsString("720 => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 710], // Caja x10", $codigo);

        config(['presentaciones' => $leida]);
        $politicaReal = $this->app->make(PoliticaPresentacionService::class);
        $this->assertSame(['version' => '1.0.1', 'tipo_envase_primario' => 'vial', 'operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true],
            $politicaReal->clasificacion($producto, $unidad, $base));
        $this->assertSame(['version' => '1.0.1', 'tipo_envase_primario' => 'vial', 'operaciones' => ['venta'], 'permite_fraccionamiento' => false],
            $politicaReal->clasificacion($producto, $base, $base));
    }

    public function test_names_are_only_comments_and_cannot_break_the_file(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $politica = $servicio->construir(['version' => '1.0.0', 'entornos' => []], $this->identidad(), [
            700 => $servicio->reglaProducto($producto, $base, 'vial', [720 => $servicio->reglaPresentacion($unidad, ['compra'])]),
        ]);
        $servicio->escribir($politica, ['productos' => [700 => "Jarabe ?> <?php exit;\n'); echo 1;"], 'presentaciones' => [720 => "Caja\r\n*/ x10"]]);

        $this->assertSame($politica, require $this->directorio.'/presentaciones.php');
        $this->assertStringContainsString("// Jarabe ? > <?php exit; '); echo 1;", (string) file_get_contents($this->directorio.'/presentaciones.php'));
    }

    public function test_other_environments_are_kept_and_only_this_installation_is_replaced(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        $otro = ['host' => '10.0.0.5', 'port' => 3306, 'database' => 'farmacia', 'server_id' => 9, 'productos' => [1 => ['x' => 1]]];
        $anterior = ['version' => '2.4.9', 'entornos' => [$otro, $this->identidad() + ['productos' => [5 => ['viejo' => true]]]]];
        $nuevo = [700 => $servicio->reglaProducto($producto, $base, 'vial', [720 => $servicio->reglaPresentacion($unidad, ['compra'])])];

        $politica = $servicio->construir($anterior, $this->identidad(), $nuevo);
        $this->assertSame('2.4.10', $politica['version']);
        $this->assertSame([$otro, $this->identidad() + ['productos' => $nuevo]], $politica['entornos']);
        $this->assertSame($nuevo, $servicio->productosAprobados($politica, $this->identidad()));

        $sinAprobaciones = $servicio->construir($anterior, $this->identidad(), []);
        $this->assertSame([$otro], $sinAprobaciones['entornos']);
        $this->assertSame([$otro, $this->identidad() + ['productos' => $nuevo]],
            $servicio->construir(['version' => '1.0.0', 'entornos' => [$otro]], $this->identidad(), $nuevo)['entornos']);
    }

    public function test_identity_comes_from_the_server_and_a_mismatch_is_refused(): void
    {
        $this->assertSame($this->identidad(), $this->servicio()->identidad());

        $this->connection->shouldReceive('selectOne')->once()
            ->with('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor')
            ->andReturn((object) ['base' => 'otra_base', 'puerto' => 3317, 'servidor' => 3317]);
        $this->expectException(RuntimeException::class);
        $this->servicio()->identidad();
    }

    public function test_rules_without_an_admitted_package_or_operation_are_refused(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $servicio = $this->servicio();
        foreach ([
            fn (): mixed => $servicio->reglaPresentacion($unidad, []),
            fn (): mixed => $servicio->reglaPresentacion($unidad, ['inyeccion']),
            fn (): mixed => $servicio->reglaProducto($producto, $base, 'deducido del nombre', [720 => []]),
            fn (): mixed => $servicio->reglaProducto($producto, $base, 'vial', []),
            fn (): mixed => $servicio->reglaProducto($producto, $unidad, 'vial', [720 => []]),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Se aceptó una regla inválida.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_malformed_file_is_reported_instead_of_being_overwritten(): void
    {
        file_put_contents($this->directorio.'/presentaciones.php', "<?php\n\nreturn ['version' => 'uno', 'entornos' => []];\n");
        $this->expectException(RuntimeException::class);
        $this->servicio()->actual();
    }

    public function test_the_shipped_file_is_read_without_the_configuration_cache(): void
    {
        file_put_contents($this->directorio.'/presentaciones.php', $this->servicio()->codigo(['version' => '1.0.0', 'entornos' => []]));
        config(['presentaciones' => ['version' => '9.9.9', 'entornos' => 'en caché']]);

        $this->assertSame(['version' => '1.0.0', 'entornos' => []], $this->servicio()->actual());
    }

    private function servicio(): PoliticaPresentacionArchivoService
    {
        return new PoliticaPresentacionArchivoService($this->app->make(PoliticaPresentacionService::class), $this->app['config'], $this->directorio.'/presentaciones.php');
    }

    /** @return array{host: string, port: int, database: string, server_id: int} */
    private function identidad(): array
    {
        return self::IDENTIDAD;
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
