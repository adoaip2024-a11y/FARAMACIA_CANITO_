<?php

namespace Tests\Unit;

use App\Models\Categoria;
use App\Models\Producto;
use App\Services\CatalogoAuxiliarService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class CatalogoAuxiliarConsultasTest extends TestCase
{
    private ?ConnectionResolverInterface $previousResolver;

    private MySqlConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousResolver = Model::getConnectionResolver();
        $this->connection = new MySqlConnection(static function (): never {
            throw new LogicException('Estas pruebas no pueden abrir PDO ni ejecutar SQL.');
        }, 'catalogo_offline', '', ['name' => 'catalogo_offline', 'driver' => 'mysql']);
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

    /** @return iterable<string, array{string, string, list<string>, list<mixed>}> */
    public static function catalogos(): iterable
    {
        yield 'categorias' => ['categorias', 'categoria', ['id_categoria', 'nombre', 'descripcion', 'estado'], ['ACTIVO']];
        yield 'formas' => ['formasFarmaceuticas', 'forma_farmaceutica', ['id_forma_farmaceutica', 'nombre', 'descripcion'], []];
        yield 'medidas' => ['medidas', 'umedida', ['id_medida', 'nombre', 'sigla'], []];
    }

    /**
     * @param  list<string>  $columnas
     * @param  list<mixed>  $bindings
     */
    #[DataProvider('catalogos')]
    public function test_queries_use_real_columns_and_deterministic_name_and_primary_key_order(string $method, string $table, array $columnas, array $bindings): void
    {
        $query = (new CatalogoAuxiliarService)->{$method}();

        $this->assertSame($table, $query->getModel()->getTable());
        $this->assertSame($columnas, $query->getQuery()->columns);
        $this->assertSame($bindings, $query->getBindings());
        $this->assertStringContainsString('order by `nombre` asc, `'.$columnas[0].'` asc', $query->toSql());
        $this->assertStringNotContainsString('proveedor', $query->toSql());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    public function test_empty_search_does_not_add_like_filters(?string $buscar): void
    {
        $query = (new CatalogoAuxiliarService)->categorias($buscar);

        $this->assertSame(['ACTIVO'], $query->getBindings());
        $this->assertStringNotContainsString('LIKE', $query->toSql());
    }

    #[TestWith(['  dolor  ', '%dolor%'])]
    #[TestWith(['0', '%0%'])]
    #[TestWith(['50%_!', '%50!%!_!!%'])]
    #[TestWith(['a\\b', '%a\\b%'])]
    #[TestWith(["' OR 1=1 --", "%' OR 1=1 --%"])]
    public function test_search_is_bound_as_literal_text_and_cannot_escape_the_status_filter(string $buscar, string $patron): void
    {
        $query = (new CatalogoAuxiliarService)->categorias($buscar);

        $this->assertSame(['ACTIVO', $patron, $patron], $query->getBindings());
        $this->assertStringContainsString("where `estado` = ? and (`categoria`.`nombre` LIKE ? ESCAPE '!' or `categoria`.`descripcion` LIKE ? ESCAPE '!')", $query->toSql());
        $this->assertStringNotContainsString($buscar, $query->toSql());
    }

    public function test_units_can_be_searched_by_abbreviation_without_inventing_state_or_description(): void
    {
        $query = (new CatalogoAuxiliarService)->medidas('mg');

        $this->assertSame(['%mg%', '%mg%'], $query->getBindings());
        $this->assertStringContainsString('`umedida`.`sigla` LIKE ?', $query->toSql());
        $this->assertStringNotContainsString('estado', $query->toSql());
        $this->assertStringNotContainsString('descripcion', $query->toSql());
    }

    public function test_forms_can_be_searched_by_name_and_description_without_a_commercial_policy(): void
    {
        $query = (new CatalogoAuxiliarService)->formasFarmaceuticas('solución');

        $this->assertSame(['%solución%', '%solución%'], $query->getBindings());
        $this->assertStringContainsString('`forma_farmaceutica`.`descripcion` LIKE ?', $query->toSql());
        $this->assertStringNotContainsString('estado', $query->toSql());
        $this->assertStringNotContainsString(' in ', $query->toSql());
    }

    public function test_inactive_category_filter_is_explicit_and_queries_do_not_share_mutable_state(): void
    {
        $service = new CatalogoAuxiliarService;
        $inactive = $service->categorias(null, Categoria::INACTIVE_STATUS);
        $active = $service->categorias();

        $this->assertSame(['INACTIVO'], $inactive->getBindings());
        $this->assertSame(['ACTIVO'], $active->getBindings());
        $this->assertNotSame($inactive, $active);
    }

    public function test_unknown_category_states_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('El estado debe ser ACTIVO o INACTIVO.');

        (new CatalogoAuxiliarService)->categorias(null, 'Activo');
    }

    public function test_missing_product_lookup_only_selects_identifiers_and_does_not_create_records(): void
    {
        $caught = null;
        $log = $this->connection->pretend(function () use (&$caught): void {
            try {
                (new CatalogoAuxiliarService)->catalogosDeProducto(999);
            } catch (ModelNotFoundException $exception) {
                $caught = $exception;
            }
        });

        $this->assertInstanceOf(ModelNotFoundException::class, $caught);
        $this->assertSame(Producto::class, $caught->getModel());
        $this->assertCount(1, $log);
        $this->assertStringStartsWith('select `id_producto`, `id_categoria`, `id_forma_farmaceutica`, `id_medida`', $log[0]['query']);
        $this->assertSame([999], $log[0]['bindings']);
    }
}
