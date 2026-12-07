<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\PoliticaPresentacionService;
use App\Services\ProductoConsultaService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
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
use Tests\TestCase;

class UnidadComercialAdministracionTest extends TestCase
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
                static fn () => throw new LogicException('Estas pruebas HTTP no permiten abrir PDO ni ejecutar SQL.'),
                ':memory:', '', ['name' => $name, 'driver' => 'mysql'],
            ));
        }
        $presence = Mockery::mock(DatabasePresenceVerifierInterface::class);
        $presence->shouldReceive('setConnection')->withAnyArgs();
        $presence->shouldReceive('getCount')->andReturnUsing(static function (string $table, string $column, mixed $value, mixed $excludeId = null, mixed $idColumn = null, array $extra = []): int {
            if ($table !== 'unidad_comercial') {
                throw new LogicException('Tabla no autorizada en el verificador de presencia.');
            }

            return $column === 'cod_barra'
                ? ($value === 'DUPLICADO' ? 1 : 0)
                : (in_array((string) $value, ['1', '12'], true) && (string) ($extra['id_producto'] ?? '') === '7' ? 1 : 0);
        });
        $this->app->make('validator')->setPresenceVerifier($presence);
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function endpoints(): iterable
    {
        yield 'alta' => ['GET', '/catalogo/productos/7/presentaciones/nueva'];
        yield 'edicion' => ['GET', '/catalogo/productos/7/presentaciones/12/editar'];
        yield 'guardar nueva' => ['POST', '/catalogo/productos/7/presentaciones'];
        yield 'guardar cambios' => ['PATCH', '/catalogo/productos/7/presentaciones/12'];
    }

    #[DataProvider('endpoints')]
    public function test_guests_cannot_access_presentation_administration(string $method, string $url): void
    {
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar', 'actualizar');
        $this->call($method, $url)->assertRedirect(route('login'));
        $this->json($method, $url)->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_non_administrators_are_rejected(string $method, string $url): void
    {
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar', 'actualizar');
        $this->actingAs($this->account('Vendedor'))->call($method, $url)->assertForbidden();
    }

    public function test_create_form_has_csrf_and_fixed_initial_availability(): void
    {
        $this->productoDevuelto();
        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/nueva')->assertOk()
            ->assertViewIs('catalogo.unidades.form')->assertSee('name="_token"', false)
            ->assertSee('name="factor_conversion_base"', false)->assertSee('name="id_unidad_fraccionamiento"', false)
            ->assertSee('Registrar presentación inactiva')->assertSee('Después de registrarla, edítala para activarla y habilitarla.')
            ->assertSee('INACTIVO')->assertSee('Deshabilitada')->assertSee('data-product-form', false)
            ->assertDontSee('name="es_unidad_base"', false)->assertDontSee('name="estado"', false)
            ->assertDontSee('name="habilitada_compra"', false)->assertDontSee('name="habilitada_venta"', false)
            ->assertDontSee('name="tipo_envase_primario"', false);
    }

    public function test_edit_form_keeps_state_and_commercial_flags_separate_and_locks_history(): void
    {
        $this->productoDevuelto();
        $this->mock(UnidadComercialHistorialService::class)->shouldReceive('estructuraProtegida')->once()->andReturn(true);
        $response = $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/12/editar')->assertOk()
            ->assertSee('Estructura protegida.')->assertSee('name="_method" value="PATCH"', false)
            ->assertSee('name="estado"', false)->assertSee('name="habilitada_compra"', false)->assertSee('name="habilitada_venta"', false);
        $this->assertMatchesRegularExpression('/id="factor_conversion_base"[^>]*readonly/', $response->getContent());
        $this->assertMatchesRegularExpression('/id="id_unidad_fraccionamiento"[^>]*disabled/', $response->getContent());
    }

    public function test_edit_form_shows_the_stored_price_with_two_decimals(): void
    {
        $producto = $this->producto();
        $producto->unidadesComerciales->first(static fn (UnidadComercial $unidad): bool => (string) $unidad->getKey() === '12')->precio_venta = '12.5000';
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($producto);
        $this->mock(UnidadComercialHistorialService::class)->shouldReceive('estructuraProtegida')->andReturn(false);

        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/12/editar')->assertOk()
            ->assertSee('id="precio_venta" name="precio_venta" type="text" inputmode="decimal" value="12.50"', false)->assertDontSee('12.5000');
    }

    public function test_edit_form_lets_a_pending_presentation_be_approved_with_its_package_type(): void
    {
        $this->productoDevuelto();
        $this->mock(UnidadComercialHistorialService::class)->shouldReceive('estructuraProtegida')->once()->andReturn(false);
        $response = $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/12/editar')->assertOk()
            ->assertSee('<option value="ACTIVO" >ACTIVO</option>', false)
            ->assertSee('<option value="">Elige cómo viene la unidad base</option>', false)
            ->assertSee('Aprobación: pendiente. Elige el tipo de envase y marca lo que quieras habilitar.')
            ->assertDontSee('Habilitación comercial pendiente');
        foreach (['tableta' => 'Tableta', 'capsula' => 'Cápsula', 'ampolla' => 'Ampolla', 'vial' => 'Vial', 'frasco' => 'Frasco', 'tubo' => 'Tubo', 'envase' => 'Otro envase (sobre, bolsa, caja…)'] as $clave => $nombre) {
            $response->assertSee('<option value="'.$clave.'" >'.$nombre.'</option>', false);
        }
        $this->assertDoesNotMatchRegularExpression('/<input id="habilitada_(compra|venta)"[^>]*disabled/', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/name="tipo_envase_primario"(?:(?!<\/select>).)*selected/s', $response->getContent());
    }

    public function test_edit_form_shows_the_approved_package_type_of_the_product(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->twice()->with('7')->andReturn($this->producto());
        $this->mock(UnidadComercialHistorialService::class)->shouldReceive('estructuraProtegida')->once()->andReturn(false);
        $this->mock(PoliticaPresentacionService::class)->shouldReceive('clasificacion')->andReturnUsing(
            static fn (Producto $producto, UnidadComercial $unidad): ?array => (string) $unidad->getKey() === '1'
                ? ['version' => '1.0.2', 'tipo_envase_primario' => 'frasco', 'operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => false]
                : null,
        );

        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/12/editar')->assertOk()
            ->assertSee('<option value="frasco" selected>Frasco</option>', false)
            ->assertSee('Aprobación: pendiente.');
        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/1/editar')->assertOk()
            ->assertSee('<option value="frasco" selected>Frasco</option>', false)
            ->assertSee('Aprobación: Frasco · compra y venta · versión 1.0.2.');
    }

    public function test_the_package_type_is_validated_and_only_sent_when_editing(): void
    {
        $datos = $this->payload() + ['estado' => 'ACTIVO', 'habilitada_compra' => '1', 'habilitada_venta' => '0', 'tipo_envase_primario' => 'frasco'];
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('actualizar')->once()
            ->with('7', '12', $datos)->andReturn($this->unidad());
        $this->actingAs($this->account())->patch('/catalogo/productos/7/presentaciones/12', $datos)
            ->assertRedirect(route('catalogo.productos.show', 7))->assertSessionHas('status');

        $this->actingAs($this->account())->patchJson('/catalogo/productos/7/presentaciones/12', ['tipo_envase_primario' => 'caja'] + $datos)
            ->assertUnprocessable()->assertJsonValidationErrors(['tipo_envase_primario' => 'Elige un tipo de envase primario de la lista.']);
        $this->actingAs($this->account())->postJson('/catalogo/productos/7/presentaciones', $this->payload() + ['tipo_envase_primario' => 'frasco'])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo_envase_primario');
    }

    public function test_base_edit_form_never_offers_a_different_base_or_editable_factor(): void
    {
        $this->productoDevuelto();
        $response = $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/1/editar')->assertOk()
            ->assertSee('Unidad base protegida')->assertSee('La unidad base no se fracciona')
            ->assertDontSee('name="es_unidad_base"', false);
        $this->assertMatchesRegularExpression('/id="factor_conversion_base"[^>]*readonly/', $response->getContent());
    }

    #[TestWith(['000123'])]
    #[TestWith(['AbC012'])]
    public function test_registration_only_delegates_validated_attributes(string $codigo): void
    {
        $datos = $this->payload();
        $datos['nombre'] = '  Caja  ';
        $datos['cod_barra'] = '  '.$codigo.' ';
        $esperados = $this->payload();
        $esperados['cod_barra'] = $codigo;
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('registrar')->once()
            ->with('7', $esperados)->andReturn($this->unidad());
        $this->actingAs($this->account())->post('/catalogo/productos/7/presentaciones', $datos)
            ->assertRedirect(route('catalogo.productos.show', 7))->assertSessionHas('status');
    }

    public function test_editing_does_not_send_product_or_base_identity(): void
    {
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => '0', 'habilitada_venta' => '0'];
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('actualizar')->once()
            ->with('7', '12', $datos)->andReturn($this->unidad());
        $this->actingAs($this->account())->patch('/catalogo/productos/7/presentaciones/12', $datos)
            ->assertRedirect(route('catalogo.productos.show', 7))->assertSessionHas('status');
    }

    public function test_base_descriptive_edit_keeps_factor_one_and_null_destination(): void
    {
        $datos = $this->payload() + ['estado' => 'ACTIVO', 'habilitada_compra' => '0', 'habilitada_venta' => '0'];
        $datos['factor_conversion_base'] = '1';
        $datos['id_unidad_fraccionamiento'] = null;
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('actualizar')->once()
            ->with('7', '1', $datos)->andReturn($this->unidad());
        $this->actingAs($this->account())->patch('/catalogo/productos/7/presentaciones/1', $datos)->assertRedirect(route('catalogo.productos.show', 7));
    }

    #[TestWith(['estado', 'Activo'])]
    #[TestWith(['habilitada_compra', 2])]
    #[TestWith(['habilitada_venta', ['1']])]
    public function test_update_validates_state_and_each_commercial_permission(string $campo, mixed $valor): void
    {
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => '0', 'habilitada_venta' => '0'];
        $datos[$campo] = $valor;
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('actualizar');
        $this->actingAs($this->account())->patchJson('/catalogo/productos/7/presentaciones/12', $datos)
            ->assertUnprocessable()->assertJsonValidationErrors($campo);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidos(): iterable
    {
        yield 'nombre obligatorio' => ['nombre', ' '];
        yield 'sigla larga' => ['sigla', str_repeat('x', 256)];
        yield 'factor cero' => ['factor_conversion_base', '0'];
        yield 'factor negativo' => ['factor_conversion_base', '-1'];
        yield 'factor decimal' => ['factor_conversion_base', '1.5'];
        yield 'factor float' => ['factor_conversion_base', 1.25];
        yield 'factor exponencial' => ['factor_conversion_base', '1e2'];
        yield 'factor fuera de rango' => ['factor_conversion_base', '18446744073709551616'];
        yield 'factor array' => ['factor_conversion_base', []];
        yield 'destino inexistente o ajeno' => ['id_unidad_fraccionamiento', 999];
        yield 'destino obligatorio' => ['id_unidad_fraccionamiento', null];
        yield 'codigo repetido' => ['cod_barra', 'DUPLICADO'];
        yield 'codigo largo' => ['cod_barra', str_repeat('x', 256)];
        yield 'descripcion supera TEXT' => ['descripcion', str_repeat('á', 32768)];
        yield 'precio negativo' => ['precio_venta', '-1'];
        yield 'precio fraccion excesiva' => ['precio_venta', '1.00001'];
        yield 'precio fuera de rango' => ['precio_venta', '100000000000000'];
        yield 'precio exponencial' => ['precio_venta', '1e2'];
        yield 'precio float' => ['precio_venta', 2.5];
        yield 'activar alta' => ['estado', 'ACTIVO'];
        yield 'habilitar compra alta' => ['habilitada_compra', '1'];
        yield 'habilitar venta alta' => ['habilitada_venta', '1'];
    }

    #[DataProvider('invalidos')]
    public function test_invalid_fields_are_rejected_before_persistence(string $campo, mixed $valor): void
    {
        $datos = array_replace($this->payload(), [$campo => $valor]);
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos/7/presentaciones', $datos)
            ->assertUnprocessable()->assertJsonValidationErrors($campo);
    }

    #[TestWith(['id_producto', 999])]
    #[TestWith(['id_unidad_comercial', 999])]
    #[TestWith(['es_unidad_base', 1])]
    #[TestWith(['producto_base_unico', 7])]
    #[TestWith(['cantidad', 100])]
    #[TestWith(['politica', 'aprobada'])]
    public function test_clients_cannot_assign_identity_inventory_or_policy(string $campo, mixed $valor): void
    {
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/catalogo/productos/7/presentaciones', $this->payload() + [$campo => $valor])
            ->assertUnprocessable()->assertJsonValidationErrors($campo);
    }

    public function test_service_validation_errors_preserve_input_and_do_not_report_success(): void
    {
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('registrar')->once()->andThrow(
            ValidationException::withMessages(['factor_conversion_base' => 'División no exacta.']),
        );
        $this->actingAs($this->account())->from(route('catalogo.unidades.create', 7))->post('/catalogo/productos/7/presentaciones', $this->payload())
            ->assertRedirect(route('catalogo.unidades.create', 7))->assertSessionHasErrors('factor_conversion_base')
            ->assertSessionHasInput('nombre', 'Caja')->assertSessionMissing('status');
    }

    public function test_errors_do_not_expose_sql_or_bindings(): void
    {
        Log::spy();
        $exception = new QueryException('offline', 'INSERT secreto', ['TOKEN_PRIVADO'], new \PDOException('password=NO_PUBLICAR'));
        $this->mock(UnidadComercialAdministracionService::class)->shouldReceive('registrar')->once()->andThrow($exception);
        $response = $this->actingAs($this->account())->post('/catalogo/productos/7/presentaciones', $this->payload());
        $response->assertRedirect(route('catalogo.unidades.create', 7))->assertSessionHasErrors('guardar')->assertSessionMissing('status');
        Log::shouldHaveReceived('error')->once()->with('No se pudo guardar la presentación comercial.', ['tipo' => $exception::class, 'codigo' => (string) $exception->getCode()]);
        $this->assertStringNotContainsString('TOKEN_PRIVADO', json_encode(session()->get('_errors')));
    }

    public function test_missing_csrf_is_rejected_with_the_actual_middleware_enabled(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->post('/catalogo/productos/7/presentaciones', $this->payload())->assertStatus(419);
    }

    public function test_unit_from_another_product_is_not_available_in_edit_form(): void
    {
        $this->productoDevuelto();
        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/999/editar')->assertNotFound();
    }

    public function test_a_product_without_exactly_one_base_cannot_open_the_form(): void
    {
        $producto = $this->producto();
        $producto->setRelation('unidadesComerciales', new Collection([$this->unidad()]));
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($producto);
        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/nueva')->assertStatus(409);
    }

    public function test_inactive_administrator_is_logged_out_before_persistence(): void
    {
        $account = $this->account();
        $account->estado = 'INACTIVO';
        $this->mock(UnidadComercialAdministracionService::class)->shouldNotReceive('registrar');
        $this->actingAs($account)->post('/catalogo/productos/7/presentaciones', $this->payload())->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_presentations_have_no_delete_endpoint(): void
    {
        $this->actingAs($this->account())->delete('/catalogo/productos/7/presentaciones/12')->assertStatus(405);
    }

    public function test_views_escape_catalogue_text(): void
    {
        $producto = $this->producto();
        $producto->nombre = '<script>no-ejecutar</script>';
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($producto);
        $this->actingAs($this->account())->get('/catalogo/productos/7/presentaciones/nueva')
            ->assertSee('&lt;script&gt;no-ejecutar&lt;/script&gt;', false)->assertDontSee('<script>no-ejecutar</script>', false);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['nombre' => 'Caja', 'sigla' => 'CJ', 'descripcion' => null, 'factor_conversion_base' => '100',
            'id_unidad_fraccionamiento' => '1', 'cod_barra' => null, 'precio_venta' => null];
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

    private function productoDevuelto(): void
    {
        $this->mock(ProductoConsultaService::class)->shouldReceive('detalle')->once()->with('7')->andReturn($this->producto());
    }

    private function producto(): Producto
    {
        $producto = (new Producto)->newFromBuilder(['id_producto' => 7, 'nombre' => 'Paracetamol', 'estado' => 'ACTIVO']);
        $base = $this->unidad(['id_unidad_comercial' => 1, 'nombre' => 'Tableta', 'es_unidad_base' => 1,
            'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null, 'estado' => 'ACTIVO']);
        $producto->setRelation('unidadesComerciales', new Collection([$base, $this->unidad()]));
        $producto->setRelation('unidadBase', $base);

        return $producto;
    }

    /** @param array<string, mixed> $cambios */
    private function unidad(array $cambios = []): UnidadComercial
    {
        return (new UnidadComercial)->newFromBuilder(array_replace(['id_unidad_comercial' => 12, 'id_producto' => 7,
            'nombre' => 'Blíster', 'sigla' => 'BL', 'descripcion' => null, 'es_unidad_base' => 0, 'factor_conversion_base' => '10',
            'id_unidad_fraccionamiento' => 1, 'estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0,
            'precio_venta' => null, 'cod_barra' => null], $cambios));
    }
}
