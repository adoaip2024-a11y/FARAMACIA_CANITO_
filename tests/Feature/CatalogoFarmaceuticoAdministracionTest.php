<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Umedida;
use App\Models\User;
use App\Services\CatalogoFarmaceuticoAdministracionService;
use App\Services\ProductoHistorialService;
use App\Support\CatalogoFarmaceutico;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class CatalogoFarmaceuticoAdministracionTest extends TestCase
{
    /** @var array<string, int> */
    private array $locks = [];

    private bool $lockAvailable = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Los catálogos se prueban exclusivamente en SQLite en memoria.');
        }

        $pdo = $connection->getPdo();
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->sqliteCreateFunction('GET_LOCK', function (string $name, int $seconds): int {
            $this->assertMatchesRegularExpression('/\Acanito:catalogos:[a-f0-9]{32}\z/', $name);
            $this->assertSame(5, $seconds);
            if (! $this->lockAvailable) {
                return 0;
            }
            $this->locks[$name] = ($this->locks[$name] ?? 0) + 1;

            return 1;
        }, 2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', function (string $name): int {
            $this->assertArrayHasKey($name, $this->locks);
            if (--$this->locks[$name] === 0) {
                unset($this->locks[$name]);
            }

            return 1;
        }, 1);

        $schema = $connection->getSchemaBuilder();
        $schema->create('categoria', static function (Blueprint $table): void {
            $table->id('id_categoria');
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->string('estado');
        });
        $schema->create('forma_farmaceutica', static function (Blueprint $table): void {
            $table->id('id_forma_farmaceutica');
            $table->string('nombre');
            $table->text('descripcion')->nullable();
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
            $table->foreignId('id_forma_farmaceutica')->constrained('forma_farmaceutica', 'id_forma_farmaceutica')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('id_medida')->constrained('umedida', 'id_medida')->restrictOnDelete()->restrictOnUpdate();
        });
        $schema->create('unidad_comercial', static function (Blueprint $table): void {
            $table->id('id_unidad_comercial');
            $table->foreignId('id_producto')->constrained('producto', 'id_producto');
            $table->string('nombre');
            $table->string('sigla');
            $table->text('descripcion')->nullable();
            $table->string('cod_barra')->nullable()->unique();
            $table->string('estado');
            $table->boolean('es_unidad_base');
            $table->unsignedBigInteger('factor_conversion_base');
            $table->unsignedBigInteger('id_unidad_fraccionamiento')->nullable();
            $table->boolean('habilitada_compra');
            $table->boolean('habilitada_venta');
            $table->decimal('precio_venta', 18, 4)->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->locks);
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function rutasAdministrativas(): iterable
    {
        foreach (CatalogoFarmaceutico::cases() as $catalogo) {
            $base = self::ruta($catalogo);
            yield $catalogo->value.' listado' => ['GET', $base];
            yield $catalogo->value.' alta' => ['GET', $base.'/nueva'];
            yield $catalogo->value.' edición' => ['GET', $base.'/1/editar'];
            yield $catalogo->value.' guardar' => ['POST', $base];
            yield $catalogo->value.' actualizar' => ['PATCH', $base.'/1'];
        }
    }

    #[DataProvider('rutasAdministrativas')]
    public function test_routes_require_authentication_and_administrator_permission(string $method, string $url): void
    {
        $this->json($method, $url)->assertUnauthorized();
        $this->actingAs($this->cuenta('Vendedor'))->json($method, $url)->assertForbidden();
        $this->assertDatabaseEmpty('forma_farmaceutica');
        $this->assertDatabaseEmpty('umedida');
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_administrator_cannot_write(string $origen): void
    {
        $admin = $this->cuenta();
        $objetivo = ['usuario' => $admin, 'empleado' => $admin->empleado, 'rol' => $admin->rol][$origen];
        $objetivo->estado = 'INACTIVO';

        $this->actingAs($admin)->post(self::ruta(CatalogoFarmaceutico::Medida), ['nombre' => 'Unidad', 'sigla' => 'und'])
            ->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertDatabaseEmpty('umedida');
    }

    public function test_create_and_edit_form_with_its_actual_fields(): void
    {
        $ruta = self::ruta(CatalogoFarmaceutico::Forma);
        $this->actingAs($this->cuenta())->get($ruta.'/nueva')->assertOk()
            ->assertSee('Nueva forma farmacéutica')->assertSee('name="_token"', false)
            ->assertSee('name="descripcion"', false)->assertDontSee('name="sigla"', false)->assertDontSee('name="estado"', false);
        $this->post($ruta, ['nombre' => '  Jarabe  ', 'descripcion' => '  '])
            ->assertRedirect($ruta)->assertSessionHas('status', 'Registro creado correctamente.');
        $forma = FormaFarmaceutica::sole();
        $this->assertSame('Jarabe', $forma->nombre);
        $this->assertNull($forma->descripcion);
        $this->get($ruta.'/'.$forma->getKey().'/editar')->assertOk()->assertSee('Editar forma farmacéutica')
            ->assertSee('value="Jarabe"', false)->assertSee('name="_method" value="PATCH"', false);

        $this->patch($ruta.'/'.$forma->getKey(), ['nombre' => 'Jarabe', 'descripcion' => '  Solución dulce  '])
            ->assertRedirect($ruta)->assertSessionHas('status', 'Cambios guardados correctamente.');
        $this->assertSame('Solución dulce', $forma->refresh()->descripcion);
        $this->assertDatabaseCount('forma_farmaceutica', 1);
    }

    public function test_create_and_edit_measure_with_required_symbol_and_no_fictitious_fields(): void
    {
        $ruta = self::ruta(CatalogoFarmaceutico::Medida);
        $this->actingAs($this->cuenta())->get($ruta.'/nueva')->assertOk()
            ->assertSee('Nueva unidad de medida')->assertSee('name="sigla"', false)
            ->assertDontSee('name="descripcion"', false)->assertDontSee('name="estado"', false);
        $this->post($ruta, ['nombre' => ' Mililitro ', 'sigla' => ' ml '])->assertRedirect($ruta)->assertSessionHas('status');
        $medida = Umedida::sole();

        $this->get($ruta.'/'.$medida->getKey().'/editar')->assertOk()->assertSee('value="ml"', false);
        $this->patch($ruta.'/'.$medida->getKey(), ['nombre' => 'Mililitro', 'sigla' => 'mL'])->assertRedirect($ruta);
        $this->assertSame('Mililitro', $medida->refresh()->nombre);
        $this->assertSame('mL', $medida->sigla);
        $this->assertDatabaseCount('umedida', 1);
    }

    public function test_duplicate_names_and_symbols_are_rejected_during_creation_and_editing(): void
    {
        FormaFarmaceutica::factory()->create(['nombre' => ' Jarabe ']);
        $capsula = FormaFarmaceutica::factory()->create(['nombre' => 'Cápsula']);
        Umedida::factory()->create(['nombre' => ' Mililitro ', 'sigla' => ' ML ']);
        $gramo = Umedida::factory()->create(['nombre' => 'Gramo', 'sigla' => 'g']);
        $this->actingAs($this->cuenta());

        $formas = self::ruta(CatalogoFarmaceutico::Forma);
        $this->postJson($formas, ['nombre' => 'jarabe'])->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->patchJson($formas.'/'.$capsula->getKey(), ['nombre' => 'JARABE'])->assertUnprocessable()->assertJsonValidationErrors('nombre');

        $medidas = self::ruta(CatalogoFarmaceutico::Medida);
        $this->postJson($medidas, ['nombre' => 'mililitro', 'sigla' => 'vol'])->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->postJson($medidas, ['nombre' => 'Otra medida', 'sigla' => 'ml'])->assertUnprocessable()->assertJsonValidationErrors('sigla');
        $this->patchJson($medidas.'/'.$gramo->getKey(), ['nombre' => 'Mililitro', 'sigla' => 'mL'])
            ->assertUnprocessable()->assertJsonValidationErrors(['nombre', 'sigla']);

        $this->assertSame('Cápsula', $capsula->refresh()->nombre);
        $this->assertSame('g', $gramo->refresh()->sigla);
        $this->assertDatabaseCount('forma_farmaceutica', 2);
        $this->assertDatabaseCount('umedida', 2);
    }

    /** @return iterable<string, array{CatalogoFarmaceutico, array<string, mixed>, string}> */
    public static function datosInvalidos(): iterable
    {
        yield 'nombre vacío' => [CatalogoFarmaceutico::Forma, ['nombre' => '  '], 'nombre'];
        yield 'nombre largo' => [CatalogoFarmaceutico::Medida, ['nombre' => str_repeat('c', 256), 'sigla' => 'u'], 'nombre'];
        yield 'descripción no textual' => [CatalogoFarmaceutico::Forma, ['nombre' => 'Tableta', 'descripcion' => ['texto']], 'descripcion'];
        yield 'límite de bytes de TEXT' => [CatalogoFarmaceutico::Forma, ['nombre' => 'Tableta', 'descripcion' => str_repeat('é', 32768)], 'descripcion'];
        yield 'sigla obligatoria' => [CatalogoFarmaceutico::Medida, ['nombre' => 'Gramo'], 'sigla'];
        yield 'sigla no textual' => [CatalogoFarmaceutico::Medida, ['nombre' => 'Gramo', 'sigla' => ['g']], 'sigla'];
        yield 'sigla larga' => [CatalogoFarmaceutico::Medida, ['nombre' => 'Gramo', 'sigla' => str_repeat('g', 256)], 'sigla'];
        yield 'sigla en forma' => [CatalogoFarmaceutico::Forma, ['nombre' => 'Tableta', 'sigla' => 'tab'], 'sigla'];
        yield 'descripción en medida' => [CatalogoFarmaceutico::Medida, ['nombre' => 'Gramo', 'sigla' => 'g', 'descripcion' => ''], 'descripcion'];
        yield 'estado inexistente' => [CatalogoFarmaceutico::Forma, ['nombre' => 'Tableta', 'estado' => 'ACTIVO'], 'estado'];
        yield 'clave primaria manipulada' => [CatalogoFarmaceutico::Medida, ['nombre' => 'Gramo', 'sigla' => 'g', 'id_medida' => 99], 'id_medida'];
    }

    /** @param array<string, mixed> $datos */
    #[DataProvider('datosInvalidos')]
    public function test_invalid_or_unknown_fields_do_not_persist(CatalogoFarmaceutico $catalogo, array $datos, string $campo): void
    {
        $this->actingAs($this->cuenta())->postJson(self::ruta($catalogo), $datos)
            ->assertUnprocessable()->assertJsonValidationErrors($campo);

        $this->assertDatabaseEmpty($catalogo->modelo()->getTable());
    }

    public function test_search_and_pagination_use_stable_order_and_preserve_the_filter(): void
    {
        FormaFarmaceutica::factory()->create(['nombre' => 'Solución oral', 'descripcion' => '50%_!']);
        $capsula = FormaFarmaceutica::factory()->create(['nombre' => 'Cápsula dura']);
        $otra = FormaFarmaceutica::factory()->create(['nombre' => 'Cápsula dura', 'descripcion' => 'Registro histórico']);
        Umedida::factory()->create(['nombre' => 'Miligramo', 'sigla' => 'mg']);
        Umedida::factory()->create(['nombre' => 'Gramo', 'sigla' => 'g']);
        $this->actingAs($this->cuenta());

        $formas = self::ruta(CatalogoFarmaceutico::Forma);
        $result = $this->get($formas.'?'.http_build_query(['buscar' => 'Cápsula', 'por_pagina' => 1, 'pagina' => 2]))->assertOk();
        $registros = $result->viewData('registros');
        $this->assertSame(2, $registros->total());
        $this->assertSame([$otra->getKey()], $registros->getCollection()->modelKeys());
        $this->assertStringContainsString('buscar=C%C3%A1psula', $registros->url(1));
        $this->assertNotEquals($capsula->getKey(), $registros->items()[0]->getKey());
        $result->assertSee('Registro histórico');
        $this->get($formas.'?'.http_build_query(['buscar' => '50%_!']))->assertOk()->assertSee('Solución oral')->assertDontSee('Cápsula dura');

        $medidas = self::ruta(CatalogoFarmaceutico::Medida);
        $this->get($medidas.'?buscar=mg')->assertOk()->assertSee('Miligramo')->assertDontSee('Gramo');
        $this->get($medidas.'?buscar=miligramo')->assertOk()->assertSee('Miligramo');
        $this->get($medidas.'?buscar=sin-resultados')->assertOk()->assertSee('No hay registros con estos criterios.');
        $this->getJson($medidas.'?por_pagina=0')->assertUnprocessable()->assertJsonValidationErrors('por_pagina');
    }

    public function test_editing_related_catalogs_preserves_the_product_and_route_scope(): void
    {
        $producto = Producto::factory()->create();
        $antes = $producto->refresh()->getAttributes();
        $this->actingAs($this->cuenta());
        $formas = self::ruta(CatalogoFarmaceutico::Forma);
        $medidas = self::ruta(CatalogoFarmaceutico::Medida);
        $this->get($formas.'/'.$producto->id_forma_farmaceutica.'/editar')->assertOk()->assertSee('1 producto asociado');
        $this->get($medidas.'/'.$producto->id_medida.'/editar')->assertOk()->assertSee('1 producto asociado');
        $this->patch($formas.'/'.$producto->id_forma_farmaceutica, ['nombre' => 'Tableta recubierta'])->assertRedirect($formas);
        $this->patch($medidas.'/'.$producto->id_medida, ['nombre' => 'Miligramo', 'sigla' => 'mg'])->assertRedirect($medidas);
        $this->delete($formas.'/'.$producto->id_forma_farmaceutica)->assertStatus(405);
        $this->delete($medidas.'/'.$producto->id_medida)->assertStatus(405);

        $actual = $producto->fresh();
        $this->assertSame($antes, $actual->getAttributes());
        $this->assertSame('Tableta recubierta', $actual->formaFarmaceutica->nombre);
        $this->assertSame('mg', $actual->medida->sigla);
        $this->assertDatabaseEmpty('unidad_comercial');
        $this->get('/catalogo/proveedores/administrar')->assertNotFound();
        $this->get($formas.'/999/editar')->assertNotFound();
        $this->patchJson($medidas.'/999', ['nombre' => 'Gramo', 'sigla' => 'g'])->assertNotFound();
    }

    public function test_catalogues_created_from_the_admin_screens_are_available_in_product_forms(): void
    {
        $this->actingAs($this->cuenta());
        $this->get('/catalogo/productos/nuevo')->assertOk()
            ->assertSee(self::ruta(CatalogoFarmaceutico::Forma).'/nueva', false)
            ->assertSee(self::ruta(CatalogoFarmaceutico::Medida).'/nueva', false)
            ->assertSee('/catalogo/categorias/administrar/nueva', false);
        $categoria = Categoria::factory()->create(['nombre' => 'Categoría de prueba']);
        $this->post(self::ruta(CatalogoFarmaceutico::Forma), ['nombre' => 'Tableta recubierta'])->assertRedirect();
        $this->post(self::ruta(CatalogoFarmaceutico::Medida), ['nombre' => 'Miligramo', 'sigla' => 'mg'])->assertRedirect();

        $forma = FormaFarmaceutica::sole();
        $medida = Umedida::sole();
        $this->get('/catalogo/productos/nuevo')->assertOk()->assertSee('Categoría de prueba')
            ->assertSee('Tableta recubierta')->assertSee('Miligramo (mg)');

        $datos = [
            'nombre' => 'Producto sintético', 'concentracion' => '500 mg', 'contenido' => '20 tabletas', 'estado' => 'ACTIVO',
            'stock_minimo' => '0', 'requiere_vencimiento' => true, 'id_categoria' => $categoria->getKey(),
            'id_forma_farmaceutica' => $forma->getKey(), 'id_medida' => $medida->getKey(),
            'base' => ['nombre' => 'Tableta', 'sigla' => 'tab'],
        ];
        $this->postJson('/catalogo/productos', array_diff_key($datos, array_flip(['id_categoria', 'id_forma_farmaceutica', 'id_medida'])))
            ->assertUnprocessable()->assertJsonValidationErrors(['id_categoria', 'id_forma_farmaceutica', 'id_medida']);
        $this->postJson('/catalogo/productos', array_replace($datos, ['id_medida' => 999]))
            ->assertUnprocessable()->assertJsonValidationErrors('id_medida');
        $this->assertDatabaseEmpty('producto');
        $this->post('/catalogo/productos', $datos)->assertRedirect();
        $producto = Producto::sole();
        $this->assertTrue($producto->categoria->is($categoria));
        $this->assertTrue($producto->formaFarmaceutica->is($forma));
        $this->assertTrue($producto->medida->is($medida));
        $this->assertSame('1', $producto->unidadBase->factor_conversion_base);

        $this->mock(ProductoHistorialService::class)->shouldReceive('tieneHistorial')->once()->andReturnTrue();
        $editar = $this->get('/catalogo/productos/'.$producto->getKey().'/editar')->assertOk();
        foreach (['Categoría de prueba', 'Tableta recubierta', 'Miligramo (mg)'] as $opcion) {
            $this->assertMatchesRegularExpression('/<option[^>]*\bselected\b[^>]*>'.preg_quote($opcion, '/').'<\/option>/u', $editar->getContent());
        }
        $this->get('/catalogo/productos')->assertOk()
            ->assertSeeInOrder(['Categorías</a>', 'Formas farmacéuticas</a>', 'Unidades de medida</a>', 'Productos</a>'], false);
    }

    #[TestWith([CatalogoFarmaceutico::Forma, 'POST', ''])]
    #[TestWith([CatalogoFarmaceutico::Medida, 'PATCH', '/1'])]
    public function test_mutations_require_csrf(CatalogoFarmaceutico $catalogo, string $metodo, string $sufijo): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->cuenta())->call($metodo, self::ruta($catalogo).$sufijo, ['nombre' => 'Unidad', 'sigla' => 'u'])->assertStatus(419);
        $this->assertDatabaseEmpty($catalogo->modelo()->getTable());
    }

    public function test_lock_refusal_leaves_no_new_record_or_open_transaction(): void
    {
        $this->lockAvailable = false;
        $this->actingAs($this->cuenta())->postJson(self::ruta(CatalogoFarmaceutico::Medida), ['nombre' => 'Unidad', 'sigla' => 'u'])
            ->assertUnprocessable()->assertJsonValidationErrors('guardar');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseEmpty('umedida');
    }

    public function test_database_transaction_and_mutex_end_together_after_rollback(): void
    {
        $admin = $this->cuenta();
        try {
            DB::transaction(function () use ($admin): void {
                $service = app(CatalogoFarmaceuticoAdministracionService::class);
                $service->guardar(CatalogoFarmaceutico::Forma, ['nombre' => 'Tableta'], $admin);
                $service->guardar(CatalogoFarmaceutico::Medida, ['nombre' => 'Unidad', 'sigla' => 'u'], $admin);
                $this->assertCount(2, $this->locks);
                throw new RuntimeException('Fallo simulado.');
            });
            $this->fail('Se esperaba el fallo simulado.');
        } catch (RuntimeException $error) {
            $this->assertSame('Fallo simulado.', $error->getMessage());
        }

        $this->assertDatabaseEmpty('forma_farmaceutica');
        $this->assertDatabaseEmpty('umedida');
        $this->assertSame([], $this->locks);
    }

    private static function ruta(CatalogoFarmaceutico $catalogo): string
    {
        return '/catalogo/'.$catalogo->value.'/administrar';
    }

    private function cuenta(string $rol = 'Administrador'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $registro = User::factory()->make(['id_usuario' => 1, 'id_rol' => 2, 'id_empleado' => 3]);
        $user->setRawAttributes($registro->getAttributes(), true);
        $user->setRelation('empleado', Empleado::factory()->make(['id_empleado' => 3, 'estado' => 'ACTIVO']));
        $user->setRelation('rol', Rol::factory()->make(['id_rol' => 2, 'nombre' => $rol, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }
}
