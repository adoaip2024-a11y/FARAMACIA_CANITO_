<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Umedida;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\CatalogoAuxiliarService;
use App\Services\ProductoConsultaService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProductoLecturaTest extends TestCase
{
    private ?string $maintenanceHash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maintenanceHash = is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null;
        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
            static fn () => throw new LogicException('Estas pruebas HTTP no pueden abrir PDO ni modificar bases de datos.'),
            ':memory:', '', ['driver' => 'mysql', 'name' => $name],
        ));
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function readUrls(): iterable
    {
        yield 'listado' => ['/catalogo/productos'];
        yield 'ficha' => ['/catalogo/productos/7'];
    }

    #[DataProvider('readUrls')]
    public function test_guests_cannot_read_products(string $url): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('listar', 'detalle');

        $this->get($url)->assertRedirect(route('login'));
        $this->getJson($url)->assertUnauthorized();
    }

    #[DataProvider('readUrls')]
    public function test_non_administrators_are_denied_before_product_lookup(string $url): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('listar', 'detalle');

        $this->actingAs($this->account('Vendedor'))->get($url)->assertForbidden();
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_accounts_cannot_access_the_catalog(string $inactive): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('listar', 'detalle');

        $this->actingAs($this->account(inactive: $inactive))->get('/catalogo/productos')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_list_renders_multiple_presentations_base_and_inactive_category_without_hiding_the_product(): void
    {
        $product = $this->product('INACTIVO');
        $this->filterOptions($product);
        $this->mock(ProductoConsultaService::class)->shouldReceive('listar')->once()->with([], 25, 1)
            ->andReturn($this->page([$product]));

        $this->actingAs($this->account())->get('/catalogo/productos')->assertOk()
            ->assertViewIs('catalogo.productos.index')->assertSee('Paracetamol')->assertSee('500 mg')
            ->assertSee('Categoría inactiva')->assertSee('Analgésicos (inactiva)')
            ->assertSee('Tableta')->assertSee('Blíster')->assertSee('Caja')->assertSee('Ver ficha')
            ->assertDontSee('Registrar producto')->assertDontSee('Editar producto');
    }

    public function test_combined_filters_are_validated_trimmed_and_forwarded_with_pagination(): void
    {
        $product = $this->product();
        $this->filterOptions($product);
        $this->mock(ProductoConsultaService::class)->shouldReceive('listar')->once()
            ->with(['buscar' => '500 mg', 'cod_barra' => '000123', 'id_categoria' => '3', 'id_forma_farmaceutica' => '4', 'estado' => 'ACTIVO'], 10, 2)
            ->andReturn($this->page([$product], 21, 10, 2));

        $this->actingAs($this->account())->get('/catalogo/productos?'.http_build_query([
            'buscar' => ' 500 mg ', 'cod_barra' => ' 000123 ', 'id_categoria' => 3, 'id_forma_farmaceutica' => 4,
            'estado' => 'ACTIVO', 'por_pagina' => 10, 'pagina' => 2,
        ]))->assertOk()->assertSee('value="000123"', false)->assertSee('Página 2 de 3');
    }

    public function test_no_results_has_a_clear_empty_state(): void
    {
        $this->filterOptions($this->product());
        $this->mock(ProductoConsultaService::class)->shouldReceive('listar')->once()->with(['buscar' => 'inexistente'], 25, 1)
            ->andReturn($this->page([]));

        $this->actingAs($this->account())->get('/catalogo/productos?buscar=inexistente')->assertOk()
            ->assertSee('No encontramos productos')->assertSee('Ver todo el catálogo')->assertDontSee('Ver ficha');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidFilters(): iterable
    {
        yield 'busqueda array' => [['buscar' => ['a']], 'buscar'];
        yield 'codigo array' => [['cod_barra' => ['a']], 'cod_barra'];
        yield 'texto largo' => [['buscar' => str_repeat('a', 256)], 'buscar'];
        yield 'codigo largo' => [['cod_barra' => str_repeat('a', 256)], 'cod_barra'];
        yield 'categoria invalida' => [['id_categoria' => 'abc'], 'id_categoria'];
        yield 'categoria negativa' => [['id_categoria' => -1], 'id_categoria'];
        yield 'forma invalida' => [['id_forma_farmaceutica' => 0], 'id_forma_farmaceutica'];
        yield 'estado invalido' => [['estado' => 'Activo'], 'estado'];
        yield 'pagina cero' => [['pagina' => 0], 'pagina'];
        yield 'pagina excesiva' => [['pagina' => 100001], 'pagina'];
        yield 'por pagina cero' => [['por_pagina' => 0], 'por_pagina'];
        yield 'por pagina excesiva' => [['por_pagina' => 101], 'por_pagina'];
    }

    /** @param array<string, mixed> $filters */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_do_not_reach_queries(array $filters, string $field): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('listar');

        $this->actingAs($this->account())->getJson('/catalogo/productos?'.http_build_query($filters))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_invalid_browser_filters_redirect_to_clean_listing_instead_of_looping(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('listar');

        $this->actingAs($this->account())->get('/catalogo/productos?estado=Activo')
            ->assertRedirect(route('catalogo.productos.index'))->assertSessionHasErrors('estado');
    }

    public function test_details_keep_state_purchase_and_sale_separate_and_do_not_infer_base_from_factor_one(): void
    {
        $product = $this->product();
        $box = $product->unidadesComerciales->last();
        $box->setRawAttributes(array_replace($box->getAttributes(), ['factor_conversion_base' => 1, 'estado' => 'INACTIVO', 'habilitada_compra' => 1, 'habilitada_venta' => 0]), true);
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($product);

        $response = $this->actingAs($this->account())->get('/catalogo/productos/7')->assertOk()
            ->assertViewIs('catalogo.productos.show')->assertSee('Información del producto')->assertSee('Presentaciones comerciales')
            ->assertSeeInOrder(['Estado', 'Compra', 'Venta', 'Precio de venta', 'Código de barras'])
            ->assertSee('INACTIVO')->assertSee('000123')->assertSee('Requerida para sus lotes');
        $this->assertSame(2, substr_count($response->getContent(), '>Unidad base<'));
        $this->assertStringContainsString('catalog-base-name">Tableta<', $response->getContent());
    }

    public function test_product_text_is_escaped_in_listing_and_details(): void
    {
        $product = $this->product();
        $product->setRawAttributes(array_replace($product->getAttributes(), ['nombre' => '<script>alert(1)</script>']), true);
        $this->filterOptions($product);
        $service = $this->mock(ProductoConsultaService::class);
        $service->shouldReceive('listar')->once()->andReturn($this->page([$product]));
        $service->shouldReceive('detalle')->once()->andReturn($product);
        $this->actingAs($this->account());

        foreach (['/catalogo/productos', '/catalogo/productos/7'] as $url) {
            $this->get($url)->assertOk()->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
        }
    }

    public function test_pagination_links_keep_filters(): void
    {
        $product = $this->product();
        $this->filterOptions($product);
        $this->mock(ProductoConsultaService::class)->shouldReceive('listar')->once()->andReturnUsing(
            fn (): LengthAwarePaginator => $this->page([$product], 30, 10)->withQueryString(),
        );

        $response = $this->actingAs($this->account())->get('/catalogo/productos?buscar=500+mg&estado=ACTIVO&por_pagina=10');

        $response->assertOk()->assertSee('buscar=500%20mg', false)->assertSee('estado=ACTIVO', false)->assertSee('pagina=2', false);
    }

    public function test_missing_product_returns_404_after_authorization(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('999')
            ->andThrow((new ModelNotFoundException)->setModel(Producto::class, [999]));

        $this->actingAs($this->account())->get('/catalogo/productos/999')->assertNotFound();
    }

    public function test_non_numeric_product_route_does_not_reach_a_lookup(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldNotReceive('detalle');

        $this->get('/catalogo/productos/no-es-id')->assertNotFound();
    }

    private function account(string $role = 'Administrador', ?string $inactive = null): User
    {
        $employee = (new Empleado)->newFromBuilder(['id_empleado' => 11, 'estado' => $inactive === 'empleado' ? 'INACTIVO' : 'ACTIVO']);
        $rol = (new Rol)->newFromBuilder(['id_rol' => 2, 'nombre' => $role, 'estado' => $inactive === 'rol' ? 'INACTIVO' : 'ACTIVO']);
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes(['id_usuario' => 42, 'login' => 'lector', 'estado' => $inactive === 'usuario' ? 'INACTIVO' : 'ACTIVO', 'id_empleado' => 11, 'id_rol' => 2], true);
        $user->setRelation('empleado', $employee)->setRelation('rol', $rol);
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }

    private function product(string $categoryState = 'ACTIVO'): Producto
    {
        $product = (new Producto)->newFromBuilder([
            'id_producto' => 7, 'nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'contenido' => '100 tabletas',
            'descripcion' => null, 'estado' => 'ACTIVO', 'stock_minimo' => 20, 'requiere_vencimiento' => 1,
            'id_categoria' => 3, 'id_forma_farmaceutica' => 4, 'id_medida' => 5,
        ]);
        $units = new Collection;
        foreach (['Tableta', 'Blíster', 'Caja'] as $index => $name) {
            $units->push((new UnidadComercial)->newFromBuilder([
                'id_unidad_comercial' => $index + 1, 'id_producto' => 7, 'nombre' => $name, 'sigla' => $name,
                'factor_conversion_base' => [1, 10, 100][$index], 'es_unidad_base' => $index === 0,
                'estado' => 'ACTIVO', 'habilitada_compra' => $index === 2, 'habilitada_venta' => true,
                'precio_venta' => '2.0000', 'cod_barra' => $index === 2 ? '000123' : null,
                'id_unidad_fraccionamiento' => $index === 0 ? null : $index,
            ]));
        }
        $product->setRelation('categoria', (new Categoria)->newFromBuilder(['id_categoria' => 3, 'nombre' => 'Analgésicos', 'estado' => $categoryState]));
        $product->setRelation('formaFarmaceutica', (new FormaFarmaceutica)->newFromBuilder(['id_forma_farmaceutica' => 4, 'nombre' => 'tableta']));
        $product->setRelation('medida', (new Umedida)->newFromBuilder(['id_medida' => 5, 'nombre' => 'miligramo', 'sigla' => 'mg']));
        $product->setRelation('unidadBase', $units->first())->setRelation('unidadesComerciales', $units);
        $product->setRelation('lotes', new Collection);

        return $product;
    }

    private function filterOptions(Producto $product): void
    {
        $this->mock(CatalogoAuxiliarService::class)->shouldReceive('filtrosProductos')->andReturn([
            'categorias' => new Collection([$product->categoria]), 'formas' => new Collection([$product->formaFarmaceutica]),
        ]);
    }

    /**
     * @param  list<Producto>  $items
     * @return LengthAwarePaginator<int, Producto>
     */
    private function page(array $items, ?int $total = null, int $perPage = 25, int $page = 1): LengthAwarePaginator
    {
        return new LengthAwarePaginator(new Collection($items), $total ?? count($items), $perPage, $page, [
            'path' => route('catalogo.productos.index'), 'pageName' => 'pagina',
        ]);
    }
}
