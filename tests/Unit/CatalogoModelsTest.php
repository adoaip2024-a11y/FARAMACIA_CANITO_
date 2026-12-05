<?php

namespace Tests\Unit;

use App\Models\Categoria;
use App\Models\ExistenciaPresentacion;
use App\Models\FormaFarmaceutica;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Umedida;
use App\Models\UnidadComercial;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CatalogoModelsTest extends TestCase
{
    private Container $previousContainer;

    private ?ConnectionResolverInterface $previousResolver;

    private ?DispatcherContract $previousDispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $container = new Container;
        $faker = FakerFactory::create();
        $faker->seed(741);
        $container->instance(Generator::class, $faker);
        $container->instance(Generator::class.':en_US', $faker);
        Container::setInstance($container);
        $connection = new SQLiteConnection(static function (): never {
            throw new LogicException('Estas pruebas no permiten abrir PDO ni ejecutar SQL.');
        }, ':memory:');
        $resolver = new ConnectionResolver(['catalogo_offline' => $connection]);
        $resolver->setDefaultConnection('catalogo_offline');
        Model::setConnectionResolver($resolver);
        Model::setEventDispatcher(new Dispatcher($container));
        Model::clearBootedModels();
    }

    protected function tearDown(): void
    {
        Model::clearBootedModels();
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        if ($this->previousDispatcher !== null) {
            Model::setEventDispatcher($this->previousDispatcher);
        } else {
            Model::unsetEventDispatcher();
        }
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    /** @return iterable<string, array{class-string<Model>, string, string}> */
    public static function modelMappings(): iterable
    {
        yield 'producto' => [Producto::class, 'producto', 'id_producto'];
        yield 'unidad comercial' => [UnidadComercial::class, 'unidad_comercial', 'id_unidad_comercial'];
        yield 'categoria' => [Categoria::class, 'categoria', 'id_categoria'];
        yield 'forma farmaceutica' => [FormaFarmaceutica::class, 'forma_farmaceutica', 'id_forma_farmaceutica'];
        yield 'umedida' => [Umedida::class, 'umedida', 'id_medida'];
        yield 'lote' => [Lote::class, 'lote', 'id_lote'];
        yield 'existencia presentacion' => [ExistenciaPresentacion::class, 'existencia_presentacion', 'id_existencia_presentacion'];
    }

    /** @param class-string<Model> $modelClass */
    #[DataProvider('modelMappings')]
    public function test_models_use_approved_tables_primary_keys_and_columns(string $modelClass, string $table, string $primaryKey): void
    {
        $model = new $modelClass;
        $definition = (require __DIR__.'/../../database/canito_schema.php')['tables'][$table];

        $this->assertSame($table, $model->getTable());
        $this->assertSame($primaryKey, $model->getKeyName());
        $this->assertSame($definition['primary'], $model->getKeyName());
        $this->assertFalse($model->usesTimestamps());
        $this->assertTrue($model->getIncrementing());
        $this->assertFalse($model->isFillable($primaryKey));
        $this->assertSame([], array_diff($model->getFillable(), array_keys($definition['columns'])));
    }

    /** @return iterable<string, array{class-string<Model>, string, class-string<Model>, string, string}> */
    public static function relationships(): iterable
    {
        yield 'producto categoria' => [Producto::class, 'categoria', Categoria::class, 'id_categoria', 'id_categoria'];
        yield 'producto forma' => [Producto::class, 'formaFarmaceutica', FormaFarmaceutica::class, 'id_forma_farmaceutica', 'id_forma_farmaceutica'];
        yield 'producto medida' => [Producto::class, 'medida', Umedida::class, 'id_medida', 'id_medida'];
        yield 'producto unidades' => [Producto::class, 'unidadesComerciales', UnidadComercial::class, 'id_producto', 'id_producto'];
        yield 'producto base' => [Producto::class, 'unidadBase', UnidadComercial::class, 'id_producto', 'id_producto'];
        yield 'producto lotes' => [Producto::class, 'lotes', Lote::class, 'id_producto', 'id_producto'];
        yield 'producto existencias' => [Producto::class, 'existenciasPresentacion', ExistenciaPresentacion::class, 'id_producto', 'id_producto'];
        yield 'categoria productos' => [Categoria::class, 'productos', Producto::class, 'id_categoria', 'id_categoria'];
        yield 'forma productos' => [FormaFarmaceutica::class, 'productos', Producto::class, 'id_forma_farmaceutica', 'id_forma_farmaceutica'];
        yield 'medida productos' => [Umedida::class, 'productos', Producto::class, 'id_medida', 'id_medida'];
        yield 'unidad producto' => [UnidadComercial::class, 'producto', Producto::class, 'id_producto', 'id_producto'];
        yield 'unidad destino' => [UnidadComercial::class, 'unidadFraccionamiento', UnidadComercial::class, 'id_unidad_fraccionamiento', 'id_unidad_comercial'];
        yield 'unidad contenedoras' => [UnidadComercial::class, 'presentacionesContenedoras', UnidadComercial::class, 'id_unidad_fraccionamiento', 'id_unidad_comercial'];
        yield 'unidad existencias' => [UnidadComercial::class, 'existenciasPresentacion', ExistenciaPresentacion::class, 'id_unidad_comercial', 'id_unidad_comercial'];
        yield 'lote producto' => [Lote::class, 'producto', Producto::class, 'id_producto', 'id_producto'];
        yield 'lote existencias' => [Lote::class, 'existenciasPresentacion', ExistenciaPresentacion::class, 'id_lote', 'id_lote'];
        yield 'existencia lote' => [ExistenciaPresentacion::class, 'lote', Lote::class, 'id_lote', 'id_lote'];
        yield 'existencia unidad' => [ExistenciaPresentacion::class, 'unidadComercial', UnidadComercial::class, 'id_unidad_comercial', 'id_unidad_comercial'];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string<Model>  $relatedClass
     */
    #[DataProvider('relationships')]
    public function test_relationships_query_the_approved_foreign_and_owner_keys(string $modelClass, string $method, string $relatedClass, string $foreignKey, string $ownerKey): void
    {
        $model = new $modelClass;
        $model->forceFill([$model->getKeyName() => 42, $foreignKey => 42]);

        $relation = $model->{$method}();

        $this->assertInstanceOf($relatedClass, $relation->getRelated());
        $this->assertSame($foreignKey, $relation->getForeignKeyName());
        if ($relation instanceof BelongsTo) {
            $this->assertSame($ownerKey, $relation->getOwnerKeyName());
            $this->assertStringContainsString('."'.$ownerKey.'"', $relation->toSql());
        } else {
            $this->assertSame($ownerKey, $relation->getLocalKeyName());
            $this->assertStringContainsString('."'.$foreignKey.'"', $relation->toSql());
        }
        $this->assertContains(42, $relation->getBindings());
    }

    public function test_base_relationship_uses_the_explicit_flag_instead_of_factor_or_commercial_flags(): void
    {
        $producto = Producto::factory()->withoutParents()->make(['id_producto' => 42]);

        $relation = $producto->unidadBase();

        $this->assertStringContainsString('"es_unidad_base" = ?', $relation->toSql());
        $this->assertSame([42, true], $relation->getBindings());
        $this->assertStringNotContainsString('factor_conversion_base', $relation->toSql());
        $this->assertStringNotContainsString('habilitada_', $relation->toSql());
        $this->assertStringNotContainsString('estado', $relation->toSql());
    }

    public function test_eager_matching_keeps_presentations_with_their_own_product(): void
    {
        $first = Producto::factory()->withoutParents()->make(['id_producto' => 10]);
        $second = Producto::factory()->withoutParents()->make(['id_producto' => 20]);
        $firstUnit = UnidadComercial::factory()->make(['id_unidad_comercial' => 31, 'id_producto' => 10]);
        $secondUnit = UnidadComercial::factory()->make(['id_unidad_comercial' => 32, 'id_producto' => 20]);
        $relation = $first->unidadesComerciales();
        $parents = $relation->initRelation([$first, $second], 'unidadesComerciales');

        $matched = $relation->match($parents, new Collection([$secondUnit, $firstUnit]), 'unidadesComerciales');

        $this->assertSame($firstUnit, $matched[0]->unidadesComerciales->sole());
        $this->assertSame($secondUnit, $matched[1]->unidadesComerciales->sole());
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function commercialConditions(): iterable
    {
        yield 'active with neither operation' => ['ACTIVO', false, false];
        yield 'active purchase only' => ['ACTIVO', true, false];
        yield 'active sale only' => ['ACTIVO', false, true];
        yield 'inactive preserves both flags' => ['INACTIVO', true, true];
    }

    #[DataProvider('commercialConditions')]
    public function test_status_and_commercial_flags_remain_independent(string $estado, bool $compra, bool $venta): void
    {
        $unidad = UnidadComercial::factory()->make([
            'id_producto' => 42,
            'estado' => $estado,
            'habilitada_compra' => $compra,
            'habilitada_venta' => $venta,
        ]);

        $this->assertSame($estado, $unidad->estado);
        $this->assertSame($compra, $unidad->habilitada_compra);
        $this->assertSame($venta, $unidad->habilitada_venta);
    }

    public function test_barcode_and_generated_or_ownership_attributes_are_not_misassigned(): void
    {
        $producto = Producto::factory()->withoutParents()->make();
        $unidad = UnidadComercial::factory()->make(['id_producto' => 42, 'cod_barra' => '0000Ab123']);

        $this->assertFalse($producto->isFillable('cod_barra'));
        $this->assertSame('0000Ab123', $unidad->cod_barra);
        $this->assertFalse($unidad->isFillable('producto_base_unico'));
        $this->assertFalse($unidad->isFillable('id_producto'));
        $this->assertFalse((new FormaFarmaceutica)->isFillable('estado'));
        $this->assertFalse((new Umedida)->isFillable('estado'));
    }

    public function test_quantities_and_prices_preserve_unsigned_bigint_and_decimal_precision(): void
    {
        $producto = Producto::factory()->withoutParents()->make(['stock_minimo' => '18446744073709551615']);
        $unidad = UnidadComercial::factory()->make([
            'id_producto' => 42,
            'factor_conversion_base' => '18446744073709551615',
            'precio_venta' => '12345678901234.5678',
        ]);
        $lote = (new Lote)->newFromBuilder([
            'cantidad_inicial' => '18446744073709551615',
            'cantidad_disponible' => '0',
            'fecha_fabricacion' => null,
            'fecha_vencimiento' => '2028-05-30',
        ]);
        $existencia = (new ExistenciaPresentacion)->newFromBuilder(['cantidad' => '18446744073709551615']);

        $this->assertSame('18446744073709551615', $producto->stock_minimo);
        $this->assertSame('18446744073709551615', $unidad->factor_conversion_base);
        $this->assertSame('12345678901234.5678', $unidad->precio_venta);
        $this->assertSame('18446744073709551615', $lote->cantidad_inicial);
        $this->assertSame('0', $lote->cantidad_disponible);
        $this->assertNull($lote->fecha_fabricacion);
        $this->assertSame('2028-05-30', $lote->fecha_vencimiento->format('Y-m-d'));
        $this->assertSame('18446744073709551615', $existencia->cantidad);
    }

    public function test_inventory_models_do_not_expose_balance_mass_assignment(): void
    {
        $this->assertFalse((new Lote)->isFillable('cantidad_disponible'));
        $this->assertFalse((new ExistenciaPresentacion)->isFillable('cantidad'));
    }
}
