<?php

namespace Tests\Unit;

use App\Models\UnidadComercial;
use DomainException;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UnidadComercialFraccionamientoTest extends TestCase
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
        $faker->seed(742);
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

    /** @return iterable<string, array{list<array{int, ?int}>, int, ?int}> */
    public static function cyclicChains(): iterable
    {
        yield 'direct self reference' => [[], 10, 10];
        yield 'two presentation cycle' => [[[20, 10]], 10, 20];
        yield 'long cycle reaches edited presentation' => [[[20, 30], [30, 10]], 10, 20];
        yield 'existing cycle among ancestors' => [[[20, 30], [30, 20]], 10, 20];
    }

    /** @param list<array{int, ?int}> $chain */
    #[DataProvider('cyclicChains')]
    public function test_circular_fraccionamiento_is_rejected(array $chain, int $id, ?int $destination): void
    {
        $unidades = array_map(fn (array $row): UnidadComercial => $this->unidad($row[0], $row[1]), $chain);
        $propuesta = $this->unidad($id, $destination);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ciclo');

        $propuesta->assertFraccionamientoSinCiclos($unidades);
    }

    public function test_acyclic_box_blister_and_base_chain_is_accepted_without_mutating_models(): void
    {
        $base = $this->unidad(10, null);
        $blister = $this->unidad(20, 10);
        $caja = $this->unidad(30, 20);
        $before = [$base->getAttributes(), $blister->getAttributes(), $caja->getAttributes()];

        $caja->assertFraccionamientoSinCiclos([$base, $blister]);

        $this->assertSame($before, [$base->getAttributes(), $blister->getAttributes(), $caja->getAttributes()]);
    }

    public function test_factor_one_box_is_distinct_from_its_factor_one_base_ampoule(): void
    {
        $ampolla = $this->unidad(10, null);
        $caja = $this->unidad(20, 10);

        $caja->assertFraccionamientoSinCiclos([$ampolla]);

        $this->assertTrue($ampolla->es_unidad_base);
        $this->assertFalse($caja->es_unidad_base);
        $this->assertSame('1', $ampolla->factor_conversion_base);
        $this->assertSame('1', $caja->factor_conversion_base);
    }

    public function test_a_base_without_destination_does_not_require_any_ancestor(): void
    {
        $base = $this->unidad(10, null);

        $base->assertFraccionamientoSinCiclos([]);

        $this->assertNull($base->id_unidad_fraccionamiento);
    }

    public function test_destination_from_another_product_is_rejected(): void
    {
        $caja = $this->unidad(20, 10);
        $ajena = $this->unidad(10, null);
        $ajena->id_producto = 99;

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('mismo producto');

        $caja->assertFraccionamientoSinCiclos([$ajena]);
    }

    public function test_missing_destination_is_rejected(): void
    {
        $caja = $this->unidad(20, 10);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('debe existir');

        $caja->assertFraccionamientoSinCiclos([]);
    }

    public function test_edit_uses_proposed_destination_instead_of_old_cached_relationship(): void
    {
        $oldBase = $this->unidad(10, null);
        $caja = $this->unidad(20, null);
        $caja->syncOriginal();
        $caja->id_unidad_fraccionamiento = 30;
        $caja->setRelation('unidadFraccionamiento', $oldBase);
        $ancestor = $this->unidad(30, 20);

        $this->expectException(DomainException::class);

        $caja->assertFraccionamientoSinCiclos([$oldBase, $ancestor]);
    }

    public function test_unsaved_presentation_can_target_existing_chain(): void
    {
        $newUnit = UnidadComercial::factory()->make([
            'id_producto' => 42,
            'es_unidad_base' => false,
            'id_unidad_fraccionamiento' => 10,
        ]);

        $newUnit->assertFraccionamientoSinCiclos([$this->unidad(10, null)]);

        $this->assertNull($newUnit->getKey());
    }

    public function test_normal_eloquent_save_rejects_self_reference_before_any_sql(): void
    {
        $unidad = $this->unidad(10, 10);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('sí misma');

        $unidad->save();
    }

    public function test_normal_eloquent_save_requires_transaction_before_reading_the_graph(): void
    {
        $unidad = $this->unidad(20, 10);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('dentro de una transacción');

        $unidad->save();
    }

    private function unidad(int $id, ?int $destination): UnidadComercial
    {
        return UnidadComercial::factory()->make([
            'id_unidad_comercial' => $id,
            'id_producto' => 42,
            'es_unidad_base' => $destination === null,
            'id_unidad_fraccionamiento' => $destination,
        ]);
    }
}
