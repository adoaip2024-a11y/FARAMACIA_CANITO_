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
use App\Services\ProductoAdministracionService;
use App\Services\ProductoConsultaService;
use App\Services\ProductoHistorialService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\DatabasePresenceVerifierInterface;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ProductoAdministracionTest extends TestCase
{
    private ?string $maintenanceHash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintenanceHash = is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null;
        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('No se permite abrir PDO ni persistir registros en estas pruebas.'),
                ':memory:', '', ['driver' => 'mysql', 'name' => $name],
            ));
        }
        $presence = Mockery::mock(DatabasePresenceVerifierInterface::class);
        $presence->shouldReceive('setConnection')->withAnyArgs();
        $presence->shouldReceive('getCount')->andReturnUsing(static fn (string $table, string $column, mixed $value): int => match ($table) {
            'categoria' => in_array((string) $value, ['3', '8'], true) ? 1 : 0,
            'forma_farmaceutica' => (string) $value === '4' ? 1 : 0,
            'umedida' => (string) $value === '5' ? 1 : 0,
            'unidad_comercial' => $value === 'DUPLICADO' ? 1 : 0,
            default => throw new LogicException('Tabla no prevista por las validaciones.'),
        });
        $this->app->make('validator')->setPresenceVerifier($presence);
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'nuevo' => ['GET', '/catalogo/productos/nuevo'];
        yield 'editar' => ['GET', '/catalogo/productos/7/editar'];
        yield 'registrar' => ['POST', '/catalogo/productos'];
        yield 'guardar' => ['PATCH', '/catalogo/productos/7'];
    }

    #[DataProvider('urls')]
    public function test_guests_cannot_open_or_submit_product_forms(string $method, string $url): void
    {
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar', 'actualizar');
        $this->call($method, $url)->assertRedirect(route('login'));
        $this->json($method, $url)->assertUnauthorized();
    }

    #[DataProvider('urls')]
    public function test_non_administrators_cannot_open_or_submit_product_forms(string $method, string $url): void
    {
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar', 'actualizar');
        $this->actingAs($this->account('Vendedor'))->call($method, $url)->assertForbidden();
    }

    public function test_new_product_form_requests_explicit_base_and_uses_current_auxiliary_catalogs(): void
    {
        $this->catalogs();
        $this->actingAs($this->account())->get('/catalogo/productos/nuevo')->assertOk()->assertViewIs('catalogo.productos.form')
            ->assertSee('name="_token"', false)->assertSee('name="base[nombre]"', false)->assertSee('name="base[sigla]"', false)
            ->assertSee('Factor fijo: 1')->assertSee('Miligramo (mg)')->assertSee('Registrar producto y base')
            ->assertSee('Compra y venta quedan deshabilitadas')->assertDontSee('Proveedor')->assertDontSee('name="factor_conversion_base"', false);
    }

    public function test_edit_form_shows_history_protection_and_no_editable_unit_or_factor_fields(): void
    {
        $product = $this->product();
        $this->catalogs();
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($product);
        $this->mock(ProductoHistorialService::class)->shouldReceive('tieneHistorial')->once()->with($product)->andReturn(true);
        $response = $this->actingAs($this->account())->get('/catalogo/productos/7/editar')->assertOk()
            ->assertSee('Producto con historial.')->assertSee('name="_method" value="PATCH"', false)
            ->assertSee('Tableta')->assertDontSee('name="base[nombre]"', false)->assertDontSee('name="factor_conversion_base"', false);
        $this->assertMatchesRegularExpression('/id="concentracion"[^>]*readonly/', $response->getContent());
        $this->assertMatchesRegularExpression('/id="id_forma_farmaceutica"[^>]*disabled/', $response->getContent());
    }

    #[TestWith(['000123'])]
    #[TestWith(['AbC012'])]
    public function test_valid_registration_delegates_validated_values_without_running_persistence(string $barcode): void
    {
        $data = $this->payload();
        $data['nombre'] = '  Paracetamol  ';
        $data['base']['cod_barra'] = '  '.$barcode.'  ';
        $expected = $this->payload();
        $expected['base']['cod_barra'] = $barcode;
        $this->mock(ProductoAdministracionService::class)->shouldReceive('registrar')->once()->with($expected)->andReturn($this->product());
        $this->actingAs($this->account())->post('/catalogo/productos', $data)
            ->assertRedirect(route('catalogo.productos.show', 7))->assertSessionHas('status', 'Producto y unidad base registrados correctamente.');
    }

    public function test_valid_edit_delegates_product_attributes_only_without_running_persistence(): void
    {
        $data = $this->payload();
        unset($data['base']);
        $this->mock(ProductoAdministracionService::class)->shouldReceive('actualizar')->once()->with('7', $data)->andReturn($this->product());
        $this->actingAs($this->account())->patch('/catalogo/productos/7', $data)
            ->assertRedirect(route('catalogo.productos.show', 7))->assertSessionHas('status', 'Producto actualizado correctamente.');
    }

    public function test_large_unsigned_stock_is_forwarded_as_text_without_losing_precision(): void
    {
        $data = $this->payload();
        $data['stock_minimo'] = '18446744073709551615';
        $this->mock(ProductoAdministracionService::class)->shouldReceive('registrar')->once()->with($data)->andReturn($this->product());
        $this->actingAs($this->account())->post('/catalogo/productos', $data)->assertRedirect(route('catalogo.productos.show', 7));
    }

    public function test_empty_optional_base_fields_become_null_without_generating_codes(): void
    {
        $data = $this->payload();
        $data['base']['cod_barra'] = '   ';
        $data['base']['descripcion'] = '   ';
        $this->mock(ProductoAdministracionService::class)->shouldReceive('registrar')->once()->with($this->payload())->andReturn($this->product());
        $this->actingAs($this->account())->post('/catalogo/productos', $data)->assertRedirect(route('catalogo.productos.show', 7));
    }

    public function test_empty_payload_reports_all_required_fields_before_persistence(): void
    {
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos')->assertUnprocessable()
            ->assertJsonValidationErrors(['nombre', 'concentracion', 'contenido', 'estado', 'stock_minimo', 'requiere_vencimiento', 'id_categoria', 'id_forma_farmaceutica', 'id_medida', 'base.nombre', 'base.sigla'])
            ->assertJsonPath('errors.nombre.0', 'El campo nombre es obligatorio.');
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFields(): iterable
    {
        yield 'nombre largo' => ['nombre', str_repeat('a', 256)];
        yield 'nombre array' => ['nombre', ['dato']];
        yield 'concentracion vacia' => ['concentracion', '   '];
        yield 'contenido largo' => ['contenido', str_repeat('a', 256)];
        yield 'descripcion TEXT bytes' => ['descripcion', str_repeat('á', 32768)];
        yield 'categoria inexistente' => ['id_categoria', 999];
        yield 'forma inexistente' => ['id_forma_farmaceutica', 999];
        yield 'medida inexistente' => ['id_medida', 999];
        yield 'relacion array' => ['id_medida', [5]];
        yield 'relacion negativa' => ['id_categoria', -1];
        yield 'estado arbitrario' => ['estado', 'Activo'];
        yield 'estado array' => ['estado', ['ACTIVO']];
        yield 'stock fraccionario' => ['stock_minimo', '1.5'];
        yield 'vencimiento invalido' => ['requiere_vencimiento', 2];
        yield 'base nombre obligatorio' => ['base.nombre', ''];
        yield 'base sigla larga' => ['base.sigla', str_repeat('a', 256)];
        yield 'base codigo duplicado' => ['base.cod_barra', 'DUPLICADO'];
        yield 'base codigo largo' => ['base.cod_barra', str_repeat('1', 256)];
        yield 'base descripcion TEXT bytes' => ['base.descripcion', str_repeat('á', 32768)];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_are_rejected_before_persistence(string $field, mixed $value): void
    {
        $data = $this->payload();
        data_set($data, $field, $value);
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos', $data)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    #[TestWith(['factor_conversion_base', 2])]
    #[TestWith(['es_unidad_base', 0])]
    #[TestWith(['id_producto', 999])]
    #[TestWith(['id_unidad_fraccionamiento', 1])]
    #[TestWith(['producto_base_unico', 999])]
    #[TestWith(['habilitada_venta', 1])]
    public function test_client_cannot_assign_base_identity_conversion_or_commercial_flags(string $field, mixed $value): void
    {
        $data = $this->payload();
        $data['base'][$field] = $value;
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos', $data)->assertUnprocessable()->assertJsonValidationErrors('base');
    }

    public function test_unknown_product_relationship_or_barcode_attributes_are_rejected(): void
    {
        $data = $this->payload() + ['id_producto' => 123, 'cod_barra' => 'PRODUCTO', 'existencias' => ['cantidad' => 10]];
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos', $data)->assertUnprocessable()
            ->assertJsonValidationErrors(['id_producto', 'cod_barra', 'existencias.cantidad']);
    }

    public function test_product_update_cannot_modify_any_base_field(): void
    {
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('actualizar');
        $this->actingAs($this->account())->patchJson('/catalogo/productos/7', $this->payload())->assertUnprocessable()->assertJsonValidationErrors('base');
    }

    public function test_validation_failure_returns_to_the_form_and_preserves_input(): void
    {
        $data = $this->payload();
        $data['base']['cod_barra'] = 'DUPLICADO';
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->post('/catalogo/productos', $data)->assertRedirect(route('catalogo.productos.create'))
            ->assertSessionHasErrors('base.cod_barra')->assertSessionHasInput('nombre', 'Paracetamol');
    }

    public function test_service_validation_failure_does_not_report_success(): void
    {
        $this->mock(ProductoAdministracionService::class)->shouldReceive('registrar')->once()->andThrow(
            ValidationException::withMessages(['id_categoria' => 'Selecciona una categoría activa.']),
        );
        $this->actingAs($this->account())->from(route('catalogo.productos.create'))->post('/catalogo/productos', $this->payload())
            ->assertRedirect(route('catalogo.productos.create'))->assertSessionHasErrors('id_categoria')->assertSessionMissing('status');
    }

    #[TestWith(['POST', '/catalogo/productos', 'registrar'])]
    #[TestWith(['PATCH', '/catalogo/productos/7', 'actualizar'])]
    public function test_database_errors_preserve_form_input_without_exposing_sql_or_original_diagnostics(string $method, string $url, string $operation): void
    {
        $exception = new QueryException('offline', 'SQL PRIVADO', ['NO_PUBLICAR'], new RuntimeException('DIAGNOSTICO PRIVADO'));
        $this->mock(ProductoAdministracionService::class)->shouldReceive($operation)->once()->andThrow($exception);
        Log::shouldReceive('error')->once()->with('No se pudo completar el guardado del catálogo.', ['tipo' => QueryException::class, 'codigo' => '0']);
        $data = $this->payload();
        if ($method === 'PATCH') {
            unset($data['base']);
        }
        $route = $method === 'POST' ? route('catalogo.productos.create') : route('catalogo.productos.edit', 7);
        $this->actingAs($this->account())->call($method, $url, $data)->assertRedirect($route)
            ->assertSessionHasErrors(['guardar' => 'No se pudo completar el guardado. Conservamos el formulario para su revisión.'])
            ->assertSessionHasInput('nombre', 'Paracetamol')->assertSessionMissing('status');
    }

    public function test_no_product_deletion_endpoint_is_available(): void
    {
        $this->actingAs($this->account())->delete('/catalogo/productos/7')->assertStatus(405);
    }

    public function test_inactive_administrators_cannot_submit_product_changes(): void
    {
        $user = $this->account();
        $user->estado = 'INACTIVO';
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($user)->post('/catalogo/productos', $this->payload())->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_missing_product_stays_404_when_editing_or_submitting_changes(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('999')
            ->andThrow((new ModelNotFoundException)->setModel(Producto::class, [999]));
        $this->mock(ProductoAdministracionService::class)->shouldReceive('actualizar')->once()->with('999', Mockery::type('array'))
            ->andThrow((new ModelNotFoundException)->setModel(Producto::class, [999]));
        $this->actingAs($this->account())->get('/catalogo/productos/999/editar')->assertNotFound();
        $data = $this->payload();
        unset($data['base']);
        $this->patch('/catalogo/productos/999', $data)->assertNotFound();
    }

    public function test_form_handles_array_old_input_safely_and_escapes_text(): void
    {
        $this->catalogs();
        $this->actingAs($this->account())->withSession(['_old_input' => [
            'nombre' => ['invalido'], 'id_categoria' => [3], 'base' => ['nombre' => ['invalido']],
            'descripcion' => '<script>alert(1)</script>',
        ]])->get('/catalogo/productos/nuevo')->assertOk()->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_missing_csrf_token_returns_419_without_persistence(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->mock(ProductoAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->post('/catalogo/productos', $this->payload())->assertStatus(419);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'contenido' => '100 tabletas', 'descripcion' => null,
            'estado' => 'ACTIVO', 'stock_minimo' => '20', 'requiere_vencimiento' => '1', 'id_categoria' => '3',
            'id_forma_farmaceutica' => '4', 'id_medida' => '5',
            'base' => ['nombre' => 'Tableta', 'sigla' => 'TAB', 'descripcion' => null, 'cod_barra' => null],
        ];
    }

    private function account(string $role = 'Administrador'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes(['id_usuario' => 42, 'estado' => 'ACTIVO', 'id_rol' => 2, 'id_empleado' => 11], true);
        $user->setRelation('empleado', (new Empleado)->newFromBuilder(['id_empleado' => 11, 'estado' => 'ACTIVO']));
        $user->setRelation('rol', (new Rol)->newFromBuilder(['id_rol' => 2, 'nombre' => $role, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }

    private function product(): Producto
    {
        $attributes = $this->payload();
        unset($attributes['base']);
        $producto = (new Producto)->newFromBuilder($attributes + ['id_producto' => 7]);
        $producto->setRelation('unidadBase', (new UnidadComercial)->newFromBuilder([
            'id_unidad_comercial' => 12, 'id_producto' => 7, 'nombre' => 'Tableta', 'sigla' => 'TAB', 'estado' => 'ACTIVO',
            'factor_conversion_base' => 1, 'es_unidad_base' => 1, 'id_unidad_fraccionamiento' => null,
        ]));

        return $producto;
    }

    private function catalogs(): void
    {
        $this->mock(CatalogoAuxiliarService::class)->shouldReceive('formularioProductos')->andReturn([
            'categorias' => new Collection([(new Categoria)->newFromBuilder(['id_categoria' => 3, 'nombre' => 'Analgésicos', 'estado' => 'ACTIVO'])]),
            'formas' => new Collection([(new FormaFarmaceutica)->newFromBuilder(['id_forma_farmaceutica' => 4, 'nombre' => 'Tableta'])]),
            'medidas' => new Collection([(new Umedida)->newFromBuilder(['id_medida' => 5, 'nombre' => 'Miligramo', 'sigla' => 'mg'])]),
        ]);
    }
}
