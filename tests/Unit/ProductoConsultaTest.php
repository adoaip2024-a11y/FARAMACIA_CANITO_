<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Services\CatalogoAuxiliarService;
use App\Services\ProductoConsultaService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ProductoConsultaTest extends TestCase
{
    private ?ConnectionResolverInterface $previousResolver;

    private MySqlConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousResolver = Model::getConnectionResolver();
        $this->connection = new MySqlConnection(static fn () => throw new LogicException('No se permite abrir PDO en estas pruebas.'), 'catalogo_offline', '', ['driver' => 'mysql']);
        $resolver = new ConnectionResolver(['catalogo_offline' => $this->connection]);
        $resolver->setDefaultConnection('catalogo_offline');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }

        parent::tearDown();
    }

    public function test_listing_has_stable_name_and_primary_key_order_without_hiding_historical_products(): void
    {
        $query = (new ProductoConsultaService)->consulta();

        $this->assertSame('producto', $query->getModel()->getTable());
        $this->assertSame([], $query->getBindings());
        $this->assertSame('select * from `producto` order by `producto`.`nombre` asc, `producto`.`id_producto` asc', $query->toSql());
        $this->assertSame(['categoria', 'formaFarmaceutica', 'medida', 'unidadBase', 'unidadesComerciales'], array_keys($query->getEagerLoads()));
    }

    #[TestWith(['  Paracetamol  ', '%Paracetamol%', 'Paracetamol'])]
    #[TestWith(['500 mg', '%500 mg%', '500 mg'])]
    #[TestWith(['50%_!', '%50!%!_!!%', '50%_!'])]
    #[TestWith(["' OR 1=1 --", "%' OR 1=1 --%", "' OR 1=1 --"])]
    public function test_search_binds_literal_name_concentration_and_exact_presentation_barcode(string $search, string $pattern, string $barcode): void
    {
        $query = (new ProductoConsultaService)->consulta(['buscar' => $search]);

        $this->assertSame([$pattern, $pattern, $barcode], $query->getBindings());
        $this->assertStringContainsString("(producto.nombre LIKE ? ESCAPE '!' or producto.concentracion LIKE ? ESCAPE '!' or exists (select * from `unidad_comercial`", $query->toSql());
        $this->assertStringContainsString('`producto`.`id_producto` = `unidad_comercial`.`id_producto` and `cod_barra` = ?', $query->toSql());
        $this->assertStringNotContainsString(' join ', $query->toSql());
        $this->assertStringNotContainsString($search, $query->toSql());
    }

    public function test_barcode_keeps_leading_zeroes_and_cannot_duplicate_a_product_with_many_presentations(): void
    {
        $query = (new ProductoConsultaService)->consulta(['cod_barra' => '  000123  ']);

        $this->assertSame(['000123'], $query->getBindings());
        $this->assertStringContainsString('where exists (select * from `unidad_comercial`', $query->toSql());
        $this->assertStringNotContainsString('producto.cod_barra', $query->toSql());
        $this->assertStringNotContainsString(' join ', $query->toSql());
        $this->assertStringNotContainsString('habilitada_venta', $query->toSql());
        $this->assertStringNotContainsString('habilitada_compra', $query->toSql());
    }

    public function test_combined_filters_apply_outside_the_search_or_group(): void
    {
        $query = (new ProductoConsultaService)->consulta(['buscar' => 'tableta', 'cod_barra' => '001', 'id_categoria' => 3, 'id_forma_farmaceutica' => 8, 'estado' => 'INACTIVO']);

        $this->assertSame(['%tableta%', '%tableta%', 'tableta', '001', 3, 8, 'INACTIVO'], $query->getBindings());
        $this->assertStringContainsString(')) and exists (', $query->toSql());
        $this->assertStringContainsString('and `producto`.`id_categoria` = ? and `producto`.`id_forma_farmaceutica` = ? and `producto`.`estado` = ?', $query->toSql());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function test_empty_search_does_not_add_filters(?string $search): void
    {
        $query = (new ProductoConsultaService)->consulta(['buscar' => $search, 'cod_barra' => $search, 'estado' => null]);

        $this->assertSame([], $query->getBindings());
        $this->assertStringNotContainsString('where', $query->toSql());
    }

    #[TestWith(['ACTIVO'])]
    #[TestWith(['INACTIVO'])]
    public function test_product_state_filter_is_independent_of_category_state(string $state): void
    {
        $query = (new ProductoConsultaService)->consulta(['estado' => $state]);

        $this->assertSame([$state], $query->getBindings());
        $this->assertStringNotContainsString('`categoria`', $query->toSql());
    }

    public function test_invalid_state_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProductoConsultaService)->consulta(['estado' => 'Activo']);
    }

    #[TestWith([0, 1])]
    #[TestWith([101, 1])]
    #[TestWith([25, 0])]
    #[TestWith([25, 100001])]
    public function test_pagination_rejects_unbounded_or_invalid_values_before_querying(int $perPage, int $page): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProductoConsultaService)->listar([], $perPage, $page);
    }

    public function test_presentation_order_and_base_flag_are_loaded_without_a_commercial_policy(): void
    {
        $query = (new ProductoConsultaService)->consulta();
        $units = $query->getModel()->unidadesComerciales();
        ($query->getEagerLoads()['unidadesComerciales'])($units);

        $this->assertStringContainsString('order by `es_unidad_base` desc, `factor_conversion_base` asc, `id_unidad_comercial` asc', $units->toSql());
        $this->assertStringNotContainsString('`estado`', $units->toSql());
        $base = (new Producto)->unidadBase()->getQuery();
        $this->assertStringContainsString('`es_unidad_base` = ?', $base->toSql());
        $this->assertSame([true], array_slice($base->getBindings(), -1));
    }

    public function test_filter_options_include_inactive_categories(): void
    {
        $query = (new CatalogoAuxiliarService)->categoriasParaFiltro();

        $this->assertSame([], $query->getBindings());
        $this->assertSame(['id_categoria', 'nombre', 'descripcion', 'estado'], $query->getQuery()->columns);
        $this->assertStringContainsString('order by `nombre` asc, `id_categoria` asc', $query->toSql());
    }

    public function test_missing_product_throws_404_exception_without_writing(): void
    {
        $caught = null;
        $log = $this->connection->pretend(function () use (&$caught): void {
            try {
                (new ProductoConsultaService)->detalle(999);
            } catch (ModelNotFoundException $exception) {
                $caught = $exception;
            }
        });

        $this->assertInstanceOf(ModelNotFoundException::class, $caught);
        $this->assertSame(Producto::class, $caught->getModel());
        $this->assertCount(1, $log);
        $this->assertStringStartsWith('select * from `producto`', $log[0]['query']);
        $this->assertSame([999], $log[0]['bindings']);
    }
}
