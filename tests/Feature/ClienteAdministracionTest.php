<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use App\Services\ClienteAdministracionService;
use App\Services\ClienteVentaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ClienteAdministracionTest extends TestCase
{
    private const BASE = '/ventas/clientes/administrar';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Los clientes se prueban exclusivamente en SQLite en memoria.');
        }
        $connection->getPdo()->exec('PRAGMA foreign_keys = ON');

        $schema = $connection->getSchemaBuilder();
        $schema->create('cliente', static function (Blueprint $table): void {
            $table->id('id_cliente');
            $table->string('nombre');
            $table->string('apellido')->nullable();
            $table->string('ci')->nullable()->unique('uq_cli_ci');
            $table->string('telefono')->nullable();
            $table->string('direccion')->nullable();
        });
        $schema->create('venta', static function (Blueprint $table): void {
            $table->id('id_venta');
            $table->string('nro_comprobante')->unique();
            $table->date('fecha');
            $table->string('hora');
            $table->decimal('monto_total', 18, 4);
            $table->string('estado');
            $table->foreignId('id_cliente')->constrained('cliente', 'id_cliente')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function rutasAdministrativas(): iterable
    {
        yield 'listado' => ['GET', self::BASE];
        yield 'alta' => ['GET', self::BASE.'/nuevo'];
        yield 'guardar' => ['POST', self::BASE];
        yield 'consulta' => ['GET', self::BASE.'/1'];
        yield 'edición' => ['GET', self::BASE.'/1/editar'];
        yield 'actualizar' => ['PATCH', self::BASE.'/1'];
        yield 'eliminar' => ['DELETE', self::BASE.'/1'];
    }

    #[DataProvider('rutasAdministrativas')]
    public function test_routes_require_authentication_and_administrator_permission(string $metodo, string $url): void
    {
        Cliente::factory()->create(['nombre' => 'Ana']);

        $this->json($metodo, $url, ['nombre' => 'Otro'])->assertUnauthorized();
        $this->actingAs($this->cuenta('Vendedor'))->json($metodo, $url, ['nombre' => 'Otro'])->assertForbidden();

        $this->assertSame(['Ana'], Cliente::query()->pluck('nombre')->all());
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_administrator_cannot_write(string $origen): void
    {
        $admin = $this->cuenta();
        $objetivo = ['usuario' => $admin, 'empleado' => $admin->empleado, 'rol' => $admin->rol][$origen];
        $objetivo->estado = 'INACTIVO';

        $this->actingAs($admin)->post(self::BASE, ['nombre' => 'Ana'])->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertDatabaseEmpty('cliente');
    }

    public function test_the_service_rejects_non_administrator_actors(): void
    {
        $this->expectException(AuthorizationException::class);

        app(ClienteAdministracionService::class)->guardar(['nombre' => 'Ana'], $this->cuenta('Vendedor'));
    }

    public function test_a_client_is_registered_consulted_and_edited(): void
    {
        $this->actingAs($this->cuenta());
        $this->get(self::BASE)->assertOk()->assertSee('No hay clientes con estos criterios.');
        $this->get(self::BASE.'/nuevo')->assertOk()->assertSee('Nuevo cliente')->assertSee('name="_token"', false)
            ->assertSee('name="ci"', false)->assertSee('name="telefono"', false)->assertDontSee('name="estado"', false);

        $this->post(self::BASE, ['nombre' => '  Ana ', 'apellido' => ' Quispe ', 'ci' => ' 1234567 LP ', 'telefono' => '   ', 'direccion' => ''])
            ->assertRedirect(self::BASE.'/1')->assertSessionHas('status', 'Cliente registrado correctamente.');
        $cliente = Cliente::sole();
        $this->assertSame(['Ana', 'Quispe', '1234567 LP', null, null], [$cliente->nombre, $cliente->apellido, $cliente->ci, $cliente->telefono, $cliente->direccion]);

        $this->get(self::BASE.'/1')->assertOk()->assertSee('Ana Quispe')->assertSee('CI 1234567 LP')->assertSee('Este cliente aún no tiene ventas.')
            ->assertSee('Eliminar cliente sin ventas')->assertSee('/ventas?id_cliente=1', false)->assertDontSee('Registro reservado');
        $this->get(self::BASE.'/1/editar')->assertOk()->assertSee('Editar cliente')->assertSee('value="Quispe"', false)
            ->assertSee('name="_method" value="PATCH"', false);
        $this->patch(self::BASE.'/1', ['nombre' => 'Ana María', 'apellido' => 'Quispe', 'ci' => '1234567 lp', 'telefono' => '+591 70000000'])
            ->assertRedirect(self::BASE.'/1')->assertSessionHas('status', 'Cliente actualizado correctamente.');

        $this->assertSame(['Ana María', '1234567 lp', '+591 70000000'], [$cliente->refresh()->nombre, $cliente->ci, $cliente->telefono]);
        $this->get(self::BASE)->assertOk()->assertSee('Ana María Quispe')->assertSee('+591 70000000');
        $this->assertDatabaseCount('cliente', 1);
    }

    public function test_the_ci_is_unique_without_regard_to_case_or_spaces(): void
    {
        Cliente::factory()->create(['nombre' => 'Ana', 'ci' => ' 123-A ']);
        $luis = Cliente::factory()->create(['nombre' => 'Luis', 'ci' => '456']);
        Cliente::factory()->create(['nombre' => 'Sin CI', 'ci' => null]);
        $this->actingAs($this->cuenta());

        $this->postJson(self::BASE, ['nombre' => 'Otra', 'ci' => '123-a'])->assertUnprocessable()
            ->assertJsonValidationErrors(['ci' => 'Ya existe un cliente con este CI.']);
        $this->patchJson(self::BASE.'/'.$luis->getKey(), ['nombre' => 'Luis', 'ci' => '123-A'])->assertUnprocessable()->assertJsonValidationErrors('ci');
        $this->post(self::BASE, ['nombre' => 'Otro sin CI'])->assertRedirect();
        $this->patch(self::BASE.'/'.$luis->getKey(), ['nombre' => 'Luis Alberto', 'ci' => ' 456 '])->assertRedirect();

        $this->assertSame(['Luis Alberto', '456'], [$luis->refresh()->nombre, $luis->ci]);
        $this->assertSame(2, Cliente::query()->whereNull('ci')->count());
        $this->assertDatabaseCount('cliente', 4);
    }

    public function test_a_unique_index_violation_is_reported_as_a_ci_error(): void
    {
        Cliente::factory()->create(['ci' => '123']);
        DB::connection()->getPdo()->sqliteCreateFunction('LOWER', static fn (?string $valor): string => bin2hex(random_bytes(8)), 1);
        $this->assertNotSame(DB::selectOne("SELECT LOWER('1') AS a")->a, DB::selectOne("SELECT LOWER('1') AS b")->b, 'La comprobación previa debe fallar para llegar al índice único.');

        $this->actingAs($this->cuenta())->postJson(self::BASE, ['nombre' => 'Otra', 'ci' => '123'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ci' => 'Ya existe un cliente con este CI.']);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseCount('cliente', 1);
    }

    public function test_the_reserved_unregistered_client_is_protected(): void
    {
        $reservado = Cliente::factory()->create(['nombre' => ClienteVentaService::NO_REGISTRADO, 'apellido' => null, 'ci' => null]);
        $ana = Cliente::factory()->create(['nombre' => 'Ana']);
        DB::table('venta')->insert(['nro_comprobante' => 'CAN-1', 'fecha' => '2026-12-01', 'hora' => '10:00:00', 'monto_total' => '5.0000', 'estado' => 'CONFIRMADA', 'id_cliente' => $reservado->getKey()]);
        $this->actingAs($this->cuenta());
        $ruta = self::BASE.'/'.$reservado->getKey();

        foreach (['Cliente no registrado', '  CLIENTE NO REGISTRADO  '] as $nombre) {
            $this->postJson(self::BASE, ['nombre' => $nombre, 'apellido' => 'Pérez'])->assertUnprocessable()
                ->assertJsonValidationErrors(['nombre' => 'Este nombre está reservado para las ventas sin cliente registrado.']);
        }
        $this->patchJson(self::BASE.'/'.$ana->getKey(), ['nombre' => 'cliente no registrado'])->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->patchJson($ruta, ['nombre' => 'Consumidor final'])->assertUnprocessable()
            ->assertJsonValidationErrors(['guardar' => 'El registro reservado «Cliente no registrado» lo administra Ventas y no se modifica.']);
        $this->deleteJson($ruta)->assertUnprocessable()->assertJsonValidationErrors('eliminar');
        DB::table('venta')->delete();
        $this->deleteJson($ruta)->assertUnprocessable()
            ->assertJsonValidationErrors(['eliminar' => 'El registro reservado «Cliente no registrado» lo administra Ventas y no se elimina.']);

        $this->get($ruta.'/editar')->assertRedirect($ruta)->assertSessionHasErrors('guardar');
        $this->get($ruta)->assertOk()->assertSee('Registro reservado')->assertDontSee('Editar cliente')->assertDontSee('Eliminar cliente sin ventas');
        $this->get(self::BASE)->assertOk()->assertSee('Reservado para ventas sin cliente registrado.')
            ->assertDontSee('href="'.url($ruta.'/editar').'"', false)->assertSee('href="'.url(self::BASE.'/'.$ana->getKey().'/editar').'"', false);
        $this->assertSame(ClienteVentaService::NO_REGISTRADO, $reservado->refresh()->nombre);
        $this->assertSame('Ana', $ana->refresh()->nombre);
        $this->assertSame(1, Cliente::query()->whereRaw('LOWER(TRIM(nombre)) = ?', ['cliente no registrado'])->count());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function datosInvalidos(): iterable
    {
        yield 'nombre vacío' => [['nombre' => '   '], 'nombre'];
        yield 'nombre largo' => [['nombre' => str_repeat('n', 256)], 'nombre'];
        yield 'nombre no textual' => [['nombre' => ['Ana']], 'nombre'];
        yield 'CI largo' => [['nombre' => 'Ana', 'ci' => str_repeat('1', 256)], 'ci'];
        yield 'teléfono no textual' => [['nombre' => 'Ana', 'telefono' => ['700']], 'telefono'];
        yield 'dirección larga' => [['nombre' => 'Ana', 'direccion' => str_repeat('d', 256)], 'direccion'];
        yield 'clave primaria manipulada' => [['nombre' => 'Ana', 'id_cliente' => 9], 'id_cliente'];
        yield 'estado inexistente' => [['nombre' => 'Ana', 'estado' => 'ACTIVO'], 'estado'];
    }

    /** @param array<string, mixed> $datos */
    #[DataProvider('datosInvalidos')]
    public function test_invalid_or_unknown_fields_do_not_persist(array $datos, string $campo): void
    {
        $this->actingAs($this->cuenta())->postJson(self::BASE, $datos)->assertUnprocessable()->assertJsonValidationErrors($campo);

        $this->assertDatabaseEmpty('cliente');
    }

    public function test_only_clients_without_sales_can_be_deleted_and_recent_sales_are_listed(): void
    {
        $ana = Cliente::factory()->create(['nombre' => 'Ana']);
        $sinVentas = Cliente::factory()->create(['nombre' => 'Luis']);
        foreach (range(1, 6) as $dia) {
            DB::table('venta')->insert(['nro_comprobante' => 'CAN-00'.$dia, 'fecha' => '2026-12-0'.$dia, 'hora' => '09:30:00', 'monto_total' => $dia.'.5000',
                'estado' => 'CONFIRMADA', 'id_cliente' => $ana->getKey()]);
        }
        $this->actingAs($this->cuenta());
        $ruta = self::BASE.'/'.$ana->getKey();

        $this->get($ruta)->assertOk()->assertSee('5 de 6')->assertSeeInOrder(['CAN-006', 'CAN-005', 'CAN-004', 'CAN-003', 'CAN-002'])
            ->assertDontSee('CAN-001')->assertSee('06/12/2026 09:30:00')->assertSee('6.50')->assertDontSee('6.5000')
            ->assertSee('No se elimina: tiene ventas registradas.')->assertDontSee('Eliminar cliente sin ventas');
        $this->get($ruta.'/editar')->assertOk()->assertSee('Este cliente tiene 6 ventas registradas.');
        $this->deleteJson($ruta)->assertUnprocessable()
            ->assertJsonValidationErrors(['eliminar' => 'Este cliente tiene ventas registradas. Se conserva para mantener el historial.']);
        $this->delete(self::BASE.'/'.$sinVentas->getKey())->assertRedirect(self::BASE)->assertSessionHas('status', 'Cliente eliminado correctamente.');

        $this->assertSame(['Ana'], Cliente::query()->pluck('nombre')->all());
        $this->assertDatabaseCount('venta', 6);
        $this->get(self::BASE.'/999')->assertNotFound();
        $this->get(self::BASE.'/abc')->assertNotFound();
        $this->patchJson(self::BASE.'/999', ['nombre' => 'X'])->assertNotFound();
    }

    public function test_the_sale_select_receives_every_registered_client_except_the_reserved_one(): void
    {
        Cliente::factory()->create(['nombre' => 'Lucía', 'apellido' => 'Condori', 'ci' => null]);
        Cliente::factory()->create(['nombre' => ' Cliente NO registrado ', 'apellido' => null, 'ci' => null]);
        $ana = Cliente::factory()->create(['nombre' => 'Ana', 'apellido' => 'Quispe', 'ci' => '4567890 LP']);
        Cliente::factory()->create(['nombre' => 'Ana', 'apellido' => 'Flores', 'ci' => '111']);
        Cliente::factory()->count(40)->sequence(static fn ($s): array => ['nombre' => 'Zoe '.str_pad((string) $s->index, 2, '0', STR_PAD_LEFT), 'apellido' => null, 'ci' => null])->create();

        $clientes = $this->app->make(ClienteVentaService::class)->registrados();

        $this->assertCount(43, $clientes);
        $this->assertSame([['id' => '4', 'nombre' => 'Ana Flores', 'ci' => '111'], ['id' => (string) $ana->getKey(), 'nombre' => 'Ana Quispe', 'ci' => '4567890 LP'],
            ['id' => '1', 'nombre' => 'Lucía Condori', 'ci' => null]], array_slice($clientes, 0, 3));
        $this->assertSame('Zoe 39', end($clientes)['nombre']);
        $this->assertNotContains('2', array_column($clientes, 'id'));
    }

    public function test_saving_a_client_tells_open_sales_through_the_client_page(): void
    {
        $this->actingAs($this->cuenta());

        $this->post(self::BASE, ['nombre' => 'Ana', 'apellido' => 'Quispe', 'ci' => '123'])
            ->assertSessionHas('cliente_guardado', ['id' => '1', 'nombre' => 'Ana Quispe', 'ci' => '123', 'nuevo' => true]);
        $this->get(self::BASE.'/1')->assertOk()
            ->assertSee('<script type="application/json" data-client-saved>{"id":"1","nombre":"Ana Quispe","ci":"123","nuevo":true}</script>', false)
            ->assertSee('data-client-saved-notice hidden', false);
        $this->get(self::BASE.'/1')->assertOk()->assertDontSee('data-client-saved', false);

        $this->patch(self::BASE.'/1', ['nombre' => 'Ana María', 'apellido' => 'Quispe'])
            ->assertSessionHas('cliente_guardado', ['id' => '1', 'nombre' => 'Ana María Quispe', 'ci' => null, 'nuevo' => false]);
    }

    public function test_search_and_pagination_use_stable_order_and_preserve_the_filter(): void
    {
        Cliente::factory()->create(['nombre' => 'Beatriz', 'apellido' => 'Mamani', 'ci' => '50%_!', 'telefono' => null]);
        Cliente::factory()->create(['nombre' => 'Ana', 'apellido' => 'Mamani', 'ci' => '111', 'telefono' => null]);
        $carlos = Cliente::factory()->create(['nombre' => 'Carlos', 'apellido' => 'Mamani', 'ci' => '222', 'telefono' => '76543210']);
        Cliente::factory()->create(['nombre' => 'Daniel', 'apellido' => 'Rojas', 'ci' => '333', 'telefono' => null]);
        $this->actingAs($this->cuenta());

        $resultado = $this->get(self::BASE.'?'.http_build_query(['buscar' => 'mamani', 'por_pagina' => 2, 'pagina' => 2]))->assertOk();
        $clientes = $resultado->viewData('clientes');
        $this->assertSame(3, $clientes->total());
        $this->assertSame([$carlos->getKey()], $clientes->getCollection()->modelKeys());
        $this->assertStringContainsString('buscar=mamani', $clientes->url(1));
        $this->get(self::BASE.'?buscar=7654')->assertOk()->assertSee('Carlos')->assertDontSee('Daniel');
        $this->get(self::BASE.'?buscar=50%25_!')->assertOk()->assertSee('Beatriz')->assertDontSee('Carlos');
        $this->get(self::BASE.'?buscar=333')->assertOk()->assertSee('Daniel Rojas')->assertDontSee('Ana Mamani');
        $this->getJson(self::BASE.'?por_pagina=0')->assertUnprocessable()->assertJsonValidationErrors('por_pagina');
    }

    #[TestWith(['POST', ''])]
    #[TestWith(['PATCH', '/1'])]
    #[TestWith(['DELETE', '/1'])]
    public function test_mutations_require_csrf(string $metodo, string $sufijo): void
    {
        Cliente::factory()->create(['nombre' => 'Ana']);
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->actingAs($this->cuenta())->call($metodo, self::BASE.$sufijo, ['nombre' => 'Otro'])->assertStatus(419);
        $this->assertSame(['Ana'], Cliente::query()->pluck('nombre')->all());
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
