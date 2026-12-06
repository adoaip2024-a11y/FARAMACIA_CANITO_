<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PoliticaPresentacionTest extends TestCase
{
    private MySqlConnection $connection;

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
        config(['presentaciones' => $this->politica()]);
    }

    public function test_explicit_vial_classification_does_not_depend_on_names(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $producto->nombre = 'AMPOLLA';
        $unidad->nombre = 'tableta';
        $base->nombre = 'frasco';
        $regla = $this->app->make(PoliticaPresentacionService::class)->clasificacion($producto, $unidad, $base);
        $this->assertSame('vial', $regla['tipo_envase_primario']);
        $this->assertSame(['compra'], $regla['operaciones']);
        $this->assertTrue($regla['permite_fraccionamiento']);
        $this->assertSame('2.1.0', $regla['version']);
    }

    public function test_shipped_configuration_names_each_environment_explicitly_and_an_empty_policy_is_closed(): void
    {
        $politica = require __DIR__.'/../../config/presentaciones.php';
        $this->assertMatchesRegularExpression('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $politica['version']);
        $this->assertTrue(array_is_list($politica['entornos']));
        foreach ($politica['entornos'] as $entorno) {
            $this->assertIsString($entorno['host']);
            $this->assertIsInt($entorno['port']);
            $this->assertIsString($entorno['database']);
            $this->assertIsInt($entorno['server_id']);
            $this->assertIsArray($entorno['productos']);
        }
        config(['presentaciones' => ['version' => $politica['version'], 'entornos' => []]]);
        $this->connection->shouldNotReceive('selectOne');
        $this->assertNull($this->app->make(PoliticaPresentacionService::class)->clasificacion(...$this->modelos()));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function configuracionesNoAprobadas(): iterable
    {
        yield 'version ausente' => ['version', null];
        yield 'entornos malformados' => ['entornos', 'incorrecto'];
        yield 'host distinto' => ['entornos.0.host', 'localhost'];
        yield 'puerto distinto' => ['entornos.0.port', 3306];
        yield 'base distinta' => ['entornos.0.database', 'farmacia'];
        yield 'producto inexistente' => ['entornos.0.productos', []];
        yield 'forma distinta' => ['entornos.0.productos.700.id_forma_farmaceutica', 999];
        yield 'base distinta del producto' => ['entornos.0.productos.700.id_unidad_base', 999];
        yield 'envase desconocido' => ['entornos.0.productos.700.tipo_envase_primario', 'deducido del nombre'];
        yield 'presentaciones ausentes' => ['entornos.0.productos.700.presentaciones', []];
        yield 'presentaciones malformadas' => ['entornos.0.productos.700.presentaciones', 'incorrecto'];
        yield 'factor cambiado' => ['entornos.0.productos.700.presentaciones.720.factor_conversion_base', '20'];
        yield 'destino cambiado' => ['entornos.0.productos.700.presentaciones.720.id_unidad_fraccionamiento', 999];
        yield 'bandera no booleana' => ['entornos.0.productos.700.presentaciones.720.permite_fraccionamiento', 1];
        yield 'fraccionamiento no aprobado' => ['entornos.0.productos.700.presentaciones.720.permite_fraccionamiento', false];
        yield 'operacion desconocida' => ['entornos.0.productos.700.presentaciones.720.operaciones', ['venta', 'inyeccion']];
        yield 'operacion malformada' => ['entornos.0.productos.700.presentaciones.720.operaciones', [[]]];
        yield 'operacion repetida' => ['entornos.0.productos.700.presentaciones.720.operaciones', ['venta', 'venta']];
    }

    #[DataProvider('configuracionesNoAprobadas')]
    public function test_unapproved_or_stale_configuration_never_classifies(string $ruta, mixed $valor): void
    {
        $politica = $this->politica();
        data_set($politica, $ruta, $valor);
        config(['presentaciones' => $politica]);
        $this->assertNull($this->app->make(PoliticaPresentacionService::class)->clasificacion(...$this->modelos()));
    }

    public function test_runtime_server_identity_is_checked_instead_of_only_config(): void
    {
        $this->connection->shouldReceive('selectOne')->once()
            ->with('SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor')
            ->andReturn((object) ['base' => 'politica_offline', 'puerto' => 3306, 'servidor' => 3317]);
        $this->expectException(ValidationException::class);
        $this->app->make(PoliticaPresentacionService::class)->clasificacion(...$this->modelos());
    }

    public function test_unsaved_presentations_and_foreign_product_references_are_not_classified(): void
    {
        [$producto, $unidad, $base] = $this->modelos();
        $unidad->id_unidad_comercial = null;
        $this->assertNull($this->app->make(PoliticaPresentacionService::class)->clasificacion($producto, $unidad, $base));
        $unidad->id_unidad_comercial = 720;
        $unidad->id_producto = 999;
        $this->assertNull($this->app->make(PoliticaPresentacionService::class)->clasificacion($producto, $unidad, $base));
    }

    public function test_ambiguous_environment_entries_are_not_approved(): void
    {
        $politica = $this->politica();
        $politica['entornos'][] = $politica['entornos'][0];
        config(['presentaciones' => $politica]);
        $this->connection->shouldNotReceive('selectOne');
        $this->assertNull($this->app->make(PoliticaPresentacionService::class)->clasificacion(...$this->modelos()));
    }

    /** @return array<string, mixed> */
    private function politica(): array
    {
        return [
            'version' => '2.1.0',
            'entornos' => [[
                'host' => '127.0.0.1', 'port' => 3317, 'database' => 'politica_offline', 'server_id' => 3317,
                'productos' => [700 => [
                    'id_forma_farmaceutica' => 800, 'id_unidad_base' => 710, 'tipo_envase_primario' => 'vial',
                    'presentaciones' => [720 => [
                        'operaciones' => ['compra'], 'permite_fraccionamiento' => true,
                        'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 710,
                    ]],
                ]],
            ]],
        ];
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
