<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\TipoPago;
use App\Models\User;
use App\Services\TipoPagoAdministracionService;
use App\Services\VentaPagoService;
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

class TipoPagoAdministracionTest extends TestCase
{
    private const BASE = '/ventas/metodos-pago';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Los métodos de pago se prueban exclusivamente en SQLite en memoria.');
        }
        $connection->getPdo()->exec('PRAGMA foreign_keys = ON');

        $schema = $connection->getSchemaBuilder();
        $schema->create('tipo_pago', static function (Blueprint $table): void {
            $table->id('id_tipo_pago');
            $table->string('nombre');
            $table->string('estado');
        });
        $schema->create('detalle_pago', static function (Blueprint $table): void {
            $table->id('id_detalle_pago');
            $table->decimal('monto', 18, 4);
            $table->dateTime('fecha_pago');
            $table->string('referencia_pago')->nullable();
            $table->foreignId('id_tipo_pago')->constrained('tipo_pago', 'id_tipo_pago')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedBigInteger('id_venta');
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function rutasAdministrativas(): iterable
    {
        yield 'listado' => ['GET', self::BASE, []];
        yield 'crear' => ['POST', self::BASE, ['medio' => 'QR']];
        yield 'cambiar estado' => ['PATCH', self::BASE.'/1', ['estado' => 'INACTIVO']];
        yield 'eliminar' => ['DELETE', self::BASE.'/1', []];
    }

    /** @param array<string, string> $datos */
    #[DataProvider('rutasAdministrativas')]
    public function test_routes_require_authentication_and_administrator_permission(string $metodo, string $url, array $datos): void
    {
        $this->tipo('EFECTIVO');

        $this->json($metodo, $url, $datos)->assertUnauthorized();
        $this->actingAs($this->cuenta('Vendedor'))->json($metodo, $url, $datos)->assertForbidden();

        $this->assertSame([['EFECTIVO', 'ACTIVO']], $this->catalogo());
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_administrator_cannot_write(string $origen): void
    {
        $admin = $this->cuenta();
        $objetivo = ['usuario' => $admin, 'empleado' => $admin->empleado, 'rol' => $admin->rol][$origen];
        $objetivo->estado = 'INACTIVO';

        $this->actingAs($admin)->post(self::BASE, ['medio' => 'EFECTIVO'])->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertDatabaseEmpty('tipo_pago');
    }

    #[TestWith(['crear'])]
    #[TestWith(['cambiarEstado'])]
    #[TestWith(['eliminar'])]
    public function test_the_service_rejects_non_administrator_actors(string $operacion): void
    {
        $this->tipo('EFECTIVO');
        $servicio = app(TipoPagoAdministracionService::class);
        $vendedor = $this->cuenta('Vendedor');

        try {
            match ($operacion) {
                'crear' => $servicio->crear('QR', $vendedor),
                'cambiarEstado' => $servicio->cambiarEstado(1, 'INACTIVO', $vendedor),
                'eliminar' => $servicio->eliminar(1, $vendedor),
            };
            $this->fail('El servicio debía rechazar al vendedor.');
        } catch (AuthorizationException) {
            $this->assertSame([['EFECTIVO', 'ACTIVO']], $this->catalogo());
        }
    }

    public function test_missing_methods_are_created_from_the_screen_until_sales_are_ready(): void
    {
        $this->actingAs($this->cuenta());
        $this->get(self::BASE)->assertOk()->assertSee('Métodos de pago')->assertSee('No hay métodos de pago registrados.')
            ->assertSee('Falta configurar <strong>Efectivo y QR</strong>. Las ventas no se pueden confirmar hasta crearlos.', false)
            ->assertSee('Crear Efectivo')->assertSee('Crear QR')->assertSee('name="_token"', false)->assertDontSee('Listo para vender');

        $this->post(self::BASE, ['medio' => 'EFECTIVO'])->assertRedirect(self::BASE)->assertSessionHas('status', 'Efectivo creado y activo para las ventas.');
        $this->get(self::BASE)->assertOk()->assertDontSee('Crear Efectivo')->assertSee('Crear QR')->assertDontSee('Listo para vender')
            ->assertSee('Falta configurar <strong>QR</strong>. Las ventas no se pueden confirmar hasta crearlo.', false)
            ->assertSee('Se ofrece en Nueva venta.');

        $this->post(self::BASE, ['medio' => 'QR'])->assertRedirect(self::BASE)->assertSessionHas('status', 'QR creado y activo para las ventas.');
        $this->get(self::BASE)->assertOk()->assertSee('Listo para vender: Efectivo y QR están activos.')->assertDontSee('Falta configurar')
            ->assertDontSee('Confirmar eliminación');

        $this->assertSame([['EFECTIVO', 'ACTIVO'], ['QR', 'ACTIVO']], $this->catalogo());
        $this->assertSame(['EFECTIVO', 'QR'], array_keys(app(VentaPagoService::class)->catalogo()));
    }

    public function test_an_existing_method_is_not_created_twice_regardless_of_case_or_spaces(): void
    {
        $this->tipo(' efectivo ');
        $this->actingAs($this->cuenta());

        $this->from(self::BASE)->post(self::BASE, ['medio' => 'EFECTIVO'])->assertRedirect(self::BASE)
            ->assertSessionHasErrors(['medio' => 'Efectivo ya está configurado.']);

        $this->assertSame([[' efectivo ', 'ACTIVO']], $this->catalogo());
    }

    /** @param array<string, mixed> $datos */
    #[TestWith([['medio' => 'TARJETA'], 'medio'])]
    #[TestWith([['medio' => 'efectivo'], 'medio'])]
    #[TestWith([[], 'medio'])]
    #[TestWith([['medio' => ['QR']], 'medio'])]
    #[TestWith([['medio' => 'QR', 'nombre' => 'Otro'], 'nombre'])]
    public function test_only_cash_or_qr_can_be_created(array $datos, string $campo): void
    {
        $this->actingAs($this->cuenta())->postJson(self::BASE, $datos)->assertUnprocessable()->assertJsonValidationErrors($campo);

        $this->assertDatabaseEmpty('tipo_pago');
    }

    public function test_methods_are_deactivated_and_reactivated_and_the_screen_explains_the_effect(): void
    {
        $this->tipo('EFECTIVO');
        $this->tipo('QR');
        $this->actingAs($this->cuenta());

        $this->patch(self::BASE.'/2', ['estado' => 'INACTIVO'])->assertRedirect(self::BASE)
            ->assertSessionHas('status', 'Método QR desactivado: ya no se ofrece en las ventas nuevas.');
        $this->get(self::BASE)->assertOk()->assertSee('Listo para vender: las ventas se cobran solo con Efectivo.')
            ->assertSee('No se ofrece mientras esté inactivo.')->assertSee('aria-label="Activar QR"', false)->assertSee('aria-label="Desactivar EFECTIVO"', false);

        $this->patch(self::BASE.'/1', ['estado' => 'INACTIVO'])->assertRedirect(self::BASE);
        $this->get(self::BASE)->assertOk()->assertDontSee('Listo para vender')
            ->assertSee('Efectivo y QR están desactivados: no se puede cobrar ninguna venta. Activa al menos uno.');
        $this->assertSame([['EFECTIVO', 'INACTIVO'], ['QR', 'INACTIVO']], $this->catalogo());

        $this->patch(self::BASE.'/2', ['estado' => 'ACTIVO'])->assertRedirect(self::BASE)->assertSessionHas('status', 'Método QR activado.');
        $this->assertSame([['EFECTIVO', 'INACTIVO'], ['QR', 'ACTIVO']], $this->catalogo());
    }

    /** @param array<string, mixed> $datos */
    #[TestWith([['estado' => 'BLOQUEADO'], 'estado'])]
    #[TestWith([['estado' => 'activo'], 'estado'])]
    #[TestWith([[], 'estado'])]
    #[TestWith([['estado' => 'ACTIVO', 'nombre' => 'Otro'], 'nombre'])]
    public function test_invalid_states_or_unknown_fields_do_not_change_the_method(array $datos, string $campo): void
    {
        $this->tipo('QR', 'INACTIVO');

        $this->actingAs($this->cuenta())->patchJson(self::BASE.'/1', $datos)->assertUnprocessable()->assertJsonValidationErrors($campo);

        $this->assertSame([['QR', 'INACTIVO']], $this->catalogo());
    }

    public function test_unknown_methods_return_not_found(): void
    {
        $this->tipo('EFECTIVO');
        $this->actingAs($this->cuenta());

        $this->patch(self::BASE.'/9', ['estado' => 'INACTIVO'])->assertNotFound();
        $this->delete(self::BASE.'/9')->assertNotFound();
        $this->get(self::BASE.'/abc')->assertNotFound();
        $this->assertSame([['EFECTIVO', 'ACTIVO']], $this->catalogo());
    }

    public function test_a_duplicate_without_payments_is_deleted_and_sales_become_ready(): void
    {
        $this->tipo('EFECTIVO');
        $this->tipo('QR');
        $this->tipo('Efectivo');
        $this->pago(1);
        $this->actingAs($this->cuenta());

        $this->get(self::BASE)->assertOk()->assertSee('Hay más de un registro para <strong>Efectivo</strong> y las ventas quedan bloqueadas.', false)
            ->assertSee('Duplicado: bloquea las ventas.')->assertDontSee('Listo para vender')
            ->assertSee('aria-label="Confirmar eliminación de Efectivo"', false)->assertDontSee('aria-label="Confirmar eliminación de EFECTIVO"', false)
            ->assertDontSee('aria-label="Confirmar eliminación de QR"', false);

        $this->from(self::BASE)->delete(self::BASE.'/1')->assertRedirect(self::BASE)
            ->assertSessionHasErrors(['eliminar' => 'Este método tiene pagos registrados. Puedes desactivarlo, pero no eliminarlo.']);
        $this->delete(self::BASE.'/3')->assertRedirect(self::BASE)->assertSessionHas('status', 'Método de pago sin pagos eliminado correctamente.');

        $this->assertSame([['EFECTIVO', 'ACTIVO'], ['QR', 'ACTIVO']], $this->catalogo());
        $this->get(self::BASE)->assertOk()->assertSee('Listo para vender: Efectivo y QR están activos.');
    }

    public function test_the_only_record_of_a_sale_method_is_kept_even_without_payments(): void
    {
        $this->tipo('EFECTIVO');
        $this->tipo('QR');
        $this->actingAs($this->cuenta());

        $this->from(self::BASE)->delete(self::BASE.'/2')->assertRedirect(self::BASE)
            ->assertSessionHasErrors(['eliminar' => 'QR es necesario para cobrar las ventas. Puedes desactivarlo, pero no eliminarlo.']);

        $this->assertSame([['EFECTIVO', 'ACTIVO'], ['QR', 'ACTIVO']], $this->catalogo());
    }

    public function test_methods_the_sale_does_not_use_are_listed_and_deleted_only_without_payments(): void
    {
        $this->tipo('EFECTIVO');
        $this->tipo('QR');
        $this->tipo('TARJETA');
        $this->tipo('TRANSFERENCIA');
        $this->pago(4);
        $this->actingAs($this->cuenta());

        $this->get(self::BASE)->assertOk()->assertSee('Listo para vender: Efectivo y QR están activos.')
            ->assertSee('No se usa: la venta solo acepta Efectivo y QR.')->assertSee('aria-label="Confirmar eliminación de TARJETA"', false)
            ->assertDontSee('aria-label="Confirmar eliminación de TRANSFERENCIA"', false);

        $this->delete(self::BASE.'/3')->assertRedirect(self::BASE);
        $this->from(self::BASE)->delete(self::BASE.'/4')->assertSessionHasErrors('eliminar');

        $this->assertSame([['EFECTIVO', 'ACTIVO'], ['QR', 'ACTIVO'], ['TRANSFERENCIA', 'ACTIVO']], $this->catalogo());
    }

    /** @param array<string, string> $datos */
    #[TestWith(['POST', '', ['medio' => 'QR']])]
    #[TestWith(['PATCH', '/1', ['estado' => 'INACTIVO']])]
    #[TestWith(['DELETE', '/1', []])]
    public function test_mutations_require_csrf(string $metodo, string $sufijo, array $datos): void
    {
        $this->tipo('TARJETA');
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->actingAs($this->cuenta())->call($metodo, self::BASE.$sufijo, $datos)->assertStatus(419);
        $this->assertSame([['TARJETA', 'ACTIVO']], $this->catalogo());
    }

    private function tipo(string $nombre, string $estado = 'ACTIVO'): TipoPago
    {
        return TipoPago::factory()->create(['nombre' => $nombre, 'estado' => $estado]);
    }

    private function pago(int $tipo): void
    {
        DB::table('detalle_pago')->insert(['monto' => '10.0000', 'fecha_pago' => '2026-12-01 10:00:00', 'id_tipo_pago' => $tipo, 'id_venta' => 1]);
    }

    /** @return list<array{string, string}> */
    private function catalogo(): array
    {
        return TipoPago::query()->orderBy('id_tipo_pago')->get()->map(static fn (TipoPago $tipo): array => [$tipo->nombre, $tipo->estado])->all();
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
