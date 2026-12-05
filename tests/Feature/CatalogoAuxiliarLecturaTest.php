<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Umedida;
use App\Models\User;
use App\Services\CatalogoAuxiliarService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CatalogoAuxiliarLecturaTest extends TestCase
{
    private MySqlConnection $connection;

    private string $maintenanceMarker;

    private ?string $maintenanceHash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenanceMarker = storage_path('framework/down');
        $this->maintenanceHash = is_file($this->maintenanceMarker) ? hash_file('sha256', $this->maintenanceMarker) : null;
        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        DB::purge('sqlite');
        DB::extend('sqlite', static function (array $config, string $name): MySqlConnection {
            return new class(static fn () => throw new LogicException('Estas pruebas no permiten abrir PDO ni escribir datos.'), ':memory:', '', ['driver' => 'mysql', 'name' => $name]) extends MySqlConnection
            {
                /** Format pretend query logs without opening PDO; this text is never executed. */
                protected function escapeString(mixed $value): string
                {
                    return "'".str_replace("'", "''", $value)."'";
                }
            };
        });
        $this->connection = DB::connection('sqlite');
        $this->connection->beforeExecuting(static function (string $sql): void {
            if (! str_starts_with(strtolower(ltrim($sql)), 'select ')) {
                throw new LogicException('Solo se permiten consultas SELECT simuladas.');
            }
        });
    }

    protected function tearDown(): void
    {
        $after = is_file($this->maintenanceMarker) ? hash_file('sha256', $this->maintenanceMarker) : null;
        $this->assertSame($this->maintenanceHash, $after, 'Las pruebas no deben modificar el mantenimiento real.');

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function lecturaUrls(): iterable
    {
        yield 'categorias' => ['/catalogo/categorias'];
        yield 'formas' => ['/catalogo/formas-farmaceuticas'];
        yield 'medidas' => ['/catalogo/unidades-medida'];
        yield 'producto' => ['/catalogo/productos/1/catalogos'];
    }

    #[DataProvider('lecturaUrls')]
    public function test_guests_cannot_read_catalogs(string $url): void
    {
        $this->getJson($url)->assertUnauthorized();
    }

    #[TestWith(['/catalogo/categorias'])]
    #[TestWith(['/catalogo/formas-farmaceuticas'])]
    #[TestWith(['/catalogo/unidades-medida'])]
    public function test_active_administrators_receive_paginated_read_only_results(string $url): void
    {
        $this->actingAs($this->administrator());
        $response = null;

        $log = $this->connection->pretend(function () use ($url, &$response): void {
            $response = $this->getJson($url.'?por_pagina=10&pagina=2');
        });

        $response->assertOk()->assertJsonPath('data', [])
            ->assertJsonPath('per_page', 10)->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 0);
        $this->assertCount(1, $log);
        $this->assertStringStartsWith('select count(*) as `aggregate`', $log[0]['query']);
    }

    public function test_search_is_trimmed_and_default_category_state_remains_active(): void
    {
        $this->actingAs($this->administrator());
        $response = null;

        $log = $this->connection->pretend(function () use (&$response): void {
            $response = $this->getJson('/catalogo/categorias?'.http_build_query(['buscar' => '  50%_!  ']));
        });

        $response->assertOk();
        $this->assertSame(['ACTIVO', '%50!%!_!!%', '%50!%!_!!%'], $log[0]['bindings']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function invalidFilters(): iterable
    {
        yield 'search array' => ['/catalogo/categorias', ['buscar' => ['x']], 'buscar', 'La búsqueda debe ser texto.'];
        yield 'search length' => ['/catalogo/categorias', ['buscar' => str_repeat('x', 256)], 'buscar', 'La búsqueda no debe superar los 255 caracteres.'];
        yield 'category state' => ['/catalogo/categorias', ['estado' => 'Activo'], 'estado', 'El estado debe ser ACTIVO o INACTIVO.'];
        yield 'forms have no state' => ['/catalogo/formas-farmaceuticas', ['estado' => 'ACTIVO'], 'estado', 'Este catálogo no tiene un campo estado.'];
        yield 'measures have no state' => ['/catalogo/unidades-medida', ['estado' => 'ACTIVO'], 'estado', 'Este catálogo no tiene un campo estado.'];
        yield 'page size minimum' => ['/catalogo/categorias', ['por_pagina' => 0], 'por_pagina', 'La cantidad por página debe estar entre 1 y 100.'];
        yield 'page size maximum' => ['/catalogo/categorias', ['por_pagina' => 101], 'por_pagina', 'La cantidad por página debe estar entre 1 y 100.'];
        yield 'page size integer' => ['/catalogo/categorias', ['por_pagina' => 'x'], 'por_pagina', 'La cantidad por página debe ser un entero.'];
        yield 'page minimum' => ['/catalogo/categorias', ['pagina' => 0], 'pagina', 'La página debe estar entre 1 y 100000.'];
        yield 'page maximum' => ['/catalogo/categorias', ['pagina' => 100001], 'pagina', 'La página debe estar entre 1 y 100000.'];
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected_before_any_catalog_query(string $url, array $query, string $field, string $message): void
    {
        $this->actingAs($this->administrator());

        $response = $this->getJson($url.'?'.http_build_query($query));

        $response->assertUnprocessable()->assertJsonValidationErrors([$field])
            ->assertJsonPath('errors.'.$field.'.0', $message);
    }

    public function test_non_administrators_cannot_query_a_product_or_infer_its_existence(): void
    {
        $user = $this->administrator();
        $user->rol->nombre = 'Vendedor';

        $this->actingAs($user)->getJson('/catalogo/productos/999/catalogos')->assertForbidden();
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_accounts_cannot_read_catalogs(string $component): void
    {
        $user = $this->administrator();
        $target = ['usuario' => $user, 'empleado' => $user->empleado, 'rol' => $user->rol][$component];
        $target->estado = 'INACTIVO';

        $this->actingAs($user)->getJson('/catalogo/categorias')->assertRedirectToRoute('login');

        $this->assertGuest();
    }

    public function test_product_catalogs_preserve_the_related_inactive_category_without_exposing_product_details(): void
    {
        $product = Producto::factory()->make(['id_producto' => 11, 'id_categoria' => 8, 'id_forma_farmaceutica' => 9, 'id_medida' => 10]);
        $product->setRelation('categoria', Categoria::factory()->make(['id_categoria' => 8, 'estado' => 'INACTIVO']))
            ->setRelation('formaFarmaceutica', FormaFarmaceutica::factory()->make(['id_forma_farmaceutica' => 9]))
            ->setRelation('medida', Umedida::factory()->make(['id_medida' => 10]));
        $this->mock(CatalogoAuxiliarService::class)->shouldReceive('catalogosDeProducto')->once()->with('11')->andReturn($product);

        $response = $this->actingAs($this->administrator())->getJson('/catalogo/productos/11/catalogos');

        $response->assertOk()->assertJsonPath('data.id_producto', 11)
            ->assertJsonPath('data.categoria.estado', 'INACTIVO')
            ->assertJsonPath('data.forma_farmaceutica.id_forma_farmaceutica', 9)
            ->assertJsonPath('data.umedida.id_medida', 10)
            ->assertJsonMissingPath('data.nombre')->assertJsonMissingPath('data.unidades_comerciales');
    }

    public function test_missing_products_return_404_without_any_write(): void
    {
        $this->actingAs($this->administrator());
        $response = null;

        $log = $this->connection->pretend(function () use (&$response): void {
            $response = $this->getJson('/catalogo/productos/999/catalogos');
        });

        $response->assertNotFound();
        $this->assertCount(1, $log);
    }

    public function test_non_numeric_product_identifiers_do_not_reach_a_query(): void
    {
        $this->getJson('/catalogo/productos/no-es-id/catalogos')->assertNotFound();
    }

    private function administrator(): User
    {
        $employee = Empleado::factory()->make(['id_empleado' => 11]);
        $role = Rol::factory()->administrator()->make(['id_rol' => 7]);
        $record = User::factory()->make(['id_usuario' => 42, 'id_empleado' => 11, 'id_rol' => 7]);
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes($record->getAttributes(), true);
        $user->setRelation('empleado', $employee)->setRelation('rol', $role);
        $user->shouldReceive('load')->with(['empleado', 'rol'])->once()->andReturnSelf();

        return $user;
    }
}
