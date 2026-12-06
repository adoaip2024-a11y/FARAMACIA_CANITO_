<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\User;
use App\Services\CategoriaAdministracionService;
use App\Services\ProductoConsultaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class CategoriaAdministracionTest extends TestCase
{
    private int $locks = 0;

    private bool $lockAvailable = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Esta prueba solo permite SQLite efímero en memoria.');
        }
        $pdo = $connection->getPdo();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->sqliteCreateFunction('GET_LOCK', function (string $name, int $seconds): int {
            if (! $this->lockAvailable) {
                return 0;
            }
            $this->assertStringStartsWith('canito:categorias:', $name);
            $this->locks++;

            return 1;
        }, 2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', function (string $name): int {
            $this->locks--;

            return 1;
        }, 1);
        $schema = $connection->getSchemaBuilder();
        $schema->create('categoria', static function (Blueprint $table): void {
            $table->id('id_categoria');
            $table->string('nombre')->collation('NOCASE');
            $table->text('descripcion')->nullable();
            $table->string('estado');
        });
        $schema->create('forma_farmaceutica', static function (Blueprint $table): void {
            $table->id('id_forma_farmaceutica');
            $table->string('nombre');
            $table->string('descripcion')->nullable();
        });
        $schema->create('umedida', static function (Blueprint $table): void {
            $table->id('id_medida');
            $table->string('nombre');
            $table->string('sigla');
        });
        $schema->create('producto', static function (Blueprint $table): void {
            $table->id('id_producto');
            $table->string('nombre');
            $table->string('concentracion');
            $table->string('contenido');
            $table->text('descripcion')->nullable();
            $table->string('estado');
            $table->unsignedBigInteger('stock_minimo');
            $table->boolean('requiere_vencimiento');
            $table->foreignId('id_categoria')->constrained('categoria', 'id_categoria')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('id_forma_farmaceutica');
            $table->foreignId('id_medida');
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame(0, $this->locks, 'El mutex debe liberarse tras confirmar o revertir.');
        Categoria::flushEventListeners();
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    public static function endpoints(): iterable
    {
        yield ['GET', '/catalogo/categorias/administrar'];
        yield ['GET', '/catalogo/categorias/administrar/nueva'];
        yield ['GET', '/catalogo/categorias/administrar/1/editar'];
        yield ['POST', '/catalogo/categorias/administrar'];
        yield ['PATCH', '/catalogo/categorias/administrar/1'];
        yield ['DELETE', '/catalogo/categorias/administrar/1'];
    }

    #[DataProvider('endpoints')]
    public function test_all_operations_require_an_authenticated_administrator(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized();
        $this->actingAs($this->account('Vendedor'))->json($method, $path)->assertForbidden();
        $this->assertSame(0, Categoria::count());
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_user_employee_or_role_cannot_save(string $target): void
    {
        $user = $this->account();
        $model = ['usuario' => $user, 'empleado' => $user->empleado, 'rol' => $user->rol][$target];
        $model->estado = 'INACTIVO';
        $this->actingAs($user)->post('/catalogo/categorias/administrar', $this->payload())->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertSame(0, Categoria::count());
    }

    public function test_list_search_state_filter_and_stable_pagination(): void
    {
        Categoria::factory()->create(['nombre' => 'Alfa', 'descripcion' => 'Primer grupo']);
        Categoria::factory()->create(['nombre' => 'Beta', 'descripcion' => 'Especial', 'estado' => 'INACTIVO']);
        Categoria::factory()->create(['nombre' => 'Gamma', 'descripcion' => 'Especial']);
        $this->actingAs($this->account());
        $response = $this->get('/catalogo/categorias/administrar?por_pagina=2&pagina=2');
        $response->assertOk()->assertViewIs('catalogo.categorias.index')->assertSee('Gamma')->assertDontSee('Primer grupo')->assertSee('Nueva categoría');
        $response->assertSee('aria-label="Secciones del catálogo"', false)
            ->assertSee(route('catalogo.productos.index'), false);
        $this->assertMatchesRegularExpression('/<a\b[^>]*aria-current="page"\s*>\s*Categorías\s*<\/a>/u', $response->getContent());
        $this->assertSame(3, $response->viewData('categorias')->total());
        $this->assertSame(2, $response->viewData('categorias')->currentPage());
        $this->get('/catalogo/categorias/administrar?buscar=Especial&estado=INACTIVO')->assertOk()->assertSee('Beta')->assertDontSee('Gamma');
        $this->get('/catalogo/categorias/administrar?buscar=SinResultados')->assertOk()->assertSee('No hay categorías con estos criterios');
    }

    public function test_search_treats_wildcards_as_literal_text(): void
    {
        Categoria::factory()->create(['nombre' => '50%_! literal']);
        Categoria::factory()->create(['nombre' => '50xx otro']);
        $response = $this->actingAs($this->account())->get('/catalogo/categorias/administrar?'.http_build_query(['buscar' => '50%_!']));
        $response->assertOk()->assertSee('50%_! literal')->assertDontSee('50xx otro');
        $this->assertSame(1, $response->viewData('categorias')->total());
    }

    public function test_form_and_store_use_only_existing_fields_and_normalize_optional_description(): void
    {
        $this->actingAs($this->account())->get('/catalogo/categorias/administrar/nueva')->assertOk()
            ->assertSee('name="_token"', false)->assertSee('name="nombre"', false)->assertSee('name="descripcion"', false)->assertSee('name="estado"', false);
        $this->post('/catalogo/categorias/administrar', $this->payload(['nombre' => ' Analgésicos ', 'descripcion' => ' ']))
            ->assertRedirectToRoute('catalogo.categorias.admin.index')->assertSessionHas('status');
        $category = Categoria::sole();
        $this->assertSame('Analgésicos', $category->nombre);
        $this->assertNull($category->descripcion);
        $this->assertSame('ACTIVO', $category->estado);
    }

    #[TestWith([['nombre' => ' '], 'nombre'])]
    #[TestWith([['nombre' => ['x']], 'nombre'])]
    #[TestWith([['estado' => 'Activo'], 'estado'])]
    #[TestWith([['estado' => 'ACTIVADO'], 'estado'])]
    #[TestWith([['descripcion' => ['x']], 'descripcion'])]
    public function test_invalid_fields_do_not_persist(array $override, string $field): void
    {
        $this->actingAs($this->account())->postJson('/catalogo/categorias/administrar', $this->payload($override))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, Categoria::count());
    }

    public function test_lengths_and_unknown_attributes_are_rejected(): void
    {
        $this->actingAs($this->account());
        $this->postJson('/catalogo/categorias/administrar', $this->payload(['nombre' => str_repeat('n', 256)]))->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->postJson('/catalogo/categorias/administrar', $this->payload(['descripcion' => str_repeat('é', 32768)]))->assertUnprocessable()->assertJsonValidationErrors('descripcion');
        $this->postJson('/catalogo/categorias/administrar', $this->payload() + ['id_categoria' => 99])->assertUnprocessable();
        $this->assertSame(0, Categoria::count());
    }

    public function test_case_insensitive_duplicates_are_rejected_even_when_inactive(): void
    {
        Categoria::factory()->create(['nombre' => 'Analgésicos', 'estado' => 'INACTIVO']);
        $this->actingAs($this->account())->postJson('/catalogo/categorias/administrar', $this->payload(['nombre' => '  analgésicos  ']))
            ->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->assertSame(1, Categoria::count());
    }

    public function test_service_rechecks_duplicate_names_under_the_mutex(): void
    {
        Categoria::factory()->create(['nombre' => ' Analgésicos ']);
        try {
            app(CategoriaAdministracionService::class)->guardar($this->payload(), $this->account());
            $this->fail('Debe detectar el nombre normalizado incluso sin un indice UNIQUE.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('nombre', $error->errors());
        }
        $this->assertSame(1, Categoria::count());
    }

    public function test_editing_and_state_changes_preserve_product_rows_and_relationships(): void
    {
        $category = Categoria::factory()->create(['nombre' => 'Analgésicos']);
        $product = Producto::factory()->create(['id_categoria' => $category->getKey(), 'nombre' => 'Producto existente']);
        $before = $product->fresh()->getAttributes();
        $this->actingAs($this->account());
        $this->patch('/catalogo/categorias/administrar/'.$category->getKey(), $this->payload(['nombre' => 'Alivio del dolor', 'estado' => 'INACTIVO']))->assertRedirectToRoute('catalogo.categorias.admin.index');
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertSame('Alivio del dolor', $product->fresh()->categoria->nombre);
        $this->assertSame('INACTIVO', $product->fresh()->categoria->estado);
        $this->get('/catalogo/productos/'.$product->getKey().'/catalogos')->assertOk()->assertJsonPath('data.categoria.nombre', 'Alivio del dolor')->assertJsonPath('data.categoria.estado', 'INACTIVO');
        $this->get('/catalogo/categorias/administrar/'.$category->getKey().'/editar')->assertOk()
            ->assertSee('1 producto asociado')->assertSee('no modifica ni desvincula');
        $this->patch('/catalogo/categorias/administrar/'.$category->getKey(), $this->payload(['nombre' => 'Alivio del dolor', 'estado' => 'ACTIVO']))->assertRedirect();
        $this->assertSame('ACTIVO', $category->fresh()->estado);
    }

    public function test_product_list_keeps_showing_the_related_inactive_category(): void
    {
        $category = Categoria::factory()->create(['nombre' => 'Categoría conservada', 'estado' => 'INACTIVO']);
        $product = Producto::factory()->create(['id_categoria' => $category->getKey()])->load(['categoria', 'formaFarmaceutica']);
        $product->setRelation('unidadBase', null)->setRelation('unidadesComerciales', new Collection);
        $this->mock(ProductoConsultaService::class)->shouldReceive('listar')->once()->andReturn(new LengthAwarePaginator(new Collection([$product]), 1, 25));
        $this->actingAs($this->account())->get('/catalogo/productos')->assertOk()
            ->assertSee('Categoría conservada')->assertSee('Categoría inactiva')
            ->assertSee('aria-label="Secciones del catálogo"', false)
            ->assertSee(route('catalogo.categorias.admin.index'), false);
    }

    public function test_categories_with_products_cannot_be_deleted_and_empty_categories_can(): void
    {
        $used = Categoria::factory()->create();
        $product = Producto::factory()->create(['id_categoria' => $used->getKey()]);
        $empty = Categoria::factory()->create();
        $this->actingAs($this->account())->deleteJson('/catalogo/categorias/administrar/'.$used->getKey())->assertUnprocessable()->assertJsonValidationErrors('eliminar');
        $this->assertNotNull($product->fresh());
        $this->assertNotNull($used->fresh());
        $this->delete('/catalogo/categorias/administrar/'.$empty->getKey())->assertRedirectToRoute('catalogo.categorias.admin.index');
        $this->assertNull($empty->fresh());
    }

    public function test_atomicity_rolls_back_a_failure_after_inserting(): void
    {
        Categoria::created(static fn () => throw new RuntimeException('Fallo sintético de atomicidad.'));
        try {
            app(CategoriaAdministracionService::class)->guardar($this->payload(), $this->account());
            $this->fail('Debe propagarse el fallo.');
        } catch (RuntimeException $error) {
            $this->assertSame('Fallo sintético de atomicidad.', $error->getMessage());
        }
        $this->assertSame(0, Categoria::count());
        $this->assertSame(0, $this->locks);
    }

    public function test_mutex_is_kept_until_an_enclosing_transaction_commits_or_rolls_back(): void
    {
        DB::transaction(function (): void {
            app(CategoriaAdministracionService::class)->guardar($this->payload(), $this->account());
            $this->assertSame(1, $this->locks);
        });
        $this->assertSame(0, $this->locks);
        try {
            DB::transaction(function (): void {
                app(CategoriaAdministracionService::class)->guardar($this->payload(['nombre' => 'Otra']), $this->account());
                throw new RuntimeException('Revertir operación externa.');
            });
        } catch (RuntimeException) {
            $this->assertSame(0, $this->locks);
        }
        $this->assertSame(1, Categoria::count());
    }

    public function test_busy_mutex_does_not_write_or_leave_a_transaction_open(): void
    {
        $this->lockAvailable = false;
        $this->actingAs($this->account())->postJson('/catalogo/categorias/administrar', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('guardar');
        $this->assertSame(0, Categoria::count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_edit_cannot_take_another_category_name(): void
    {
        $first = Categoria::factory()->create(['nombre' => 'Primera']);
        $second = Categoria::factory()->create(['nombre' => 'Segunda']);
        $this->actingAs($this->account())->patchJson('/catalogo/categorias/administrar/'.$second->getKey(), $this->payload(['nombre' => 'primera']))
            ->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->assertSame('Primera', $first->fresh()->nombre);
        $this->assertSame('Segunda', $second->fresh()->nombre);
    }

    #[TestWith([['buscar' => ['invalido']], 'buscar'])]
    #[TestWith([['estado' => 'Activo'], 'estado'])]
    #[TestWith([['por_pagina' => 0], 'por_pagina'])]
    #[TestWith([['pagina' => 0], 'pagina'])]
    public function test_invalid_filters_are_rejected(array $filters, string $field): void
    {
        $this->actingAs($this->account())->getJson('/catalogo/categorias/administrar?'.http_build_query($filters))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_direct_service_calls_also_require_administration(): void
    {
        $this->expectException(AuthorizationException::class);
        app(CategoriaAdministracionService::class)->guardar($this->payload(), $this->account('Vendedor'));
    }

    public function test_missing_categories_return_404(): void
    {
        $this->actingAs($this->account())->get('/catalogo/categorias/administrar/999/editar')->assertNotFound();
        $this->patchJson('/catalogo/categorias/administrar/999', $this->payload())->assertNotFound();
        $this->deleteJson('/catalogo/categorias/administrar/999')->assertNotFound();
    }

    public function test_legacy_json_endpoint_remains_available(): void
    {
        Categoria::factory()->create(['nombre' => 'Analgésicos']);
        $this->actingAs($this->account())->getJson('/catalogo/categorias')->assertOk()->assertJsonPath('data.0.nombre', 'Analgésicos');
    }

    public function test_forms_escape_saved_and_invalid_old_input(): void
    {
        $this->actingAs($this->account())->withSession(['_old_input' => ['nombre' => ['invalido'], 'descripcion' => '<script>alert(1)</script>']])
            ->get('/catalogo/categorias/administrar/nueva')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    #[TestWith(['POST', '/catalogo/categorias/administrar'])]
    #[TestWith(['PATCH', '/catalogo/categorias/administrar/1'])]
    #[TestWith(['DELETE', '/catalogo/categorias/administrar/1'])]
    public function test_mutations_require_csrf(string $method, string $path): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->account())->call($method, $path, $this->payload())->assertStatus(419);
        $this->assertSame(0, Categoria::count());
    }

    private function payload(array $override = []): array
    {
        return array_replace(['nombre' => 'Analgésicos', 'descripcion' => 'Medicamentos para el dolor', 'estado' => 'ACTIVO'], $override);
    }

    private function account(string $role = 'Administrador'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $record = User::factory()->make(['id_usuario' => 1, 'id_rol' => 2, 'id_empleado' => 3]);
        $user->setRawAttributes($record->getAttributes(), true);
        $user->setRelation('empleado', Empleado::factory()->make(['id_empleado' => 3, 'estado' => 'ACTIVO']));
        $user->setRelation('rol', Rol::factory()->make(['id_rol' => 2, 'nombre' => $role, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }
}
