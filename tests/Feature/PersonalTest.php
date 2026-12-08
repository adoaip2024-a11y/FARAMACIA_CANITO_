<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use App\Services\PersonalAdministracionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

/**
 * Administración del personal con las tablas existentes `empleado`, `usuario` y `rol`.
 * Corre en SQLite con el esquema del diccionario; no crea tablas ni columnas del negocio.
 */
class PersonalTest extends TestCase
{
    use EsquemaCanitoSqlite;

    private Rol $rolAdministrador;

    private Rol $rolVendedor;

    private User $administrador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'America/La_Paz'));
        $this->rolAdministrador = Rol::factory()->administrator()->create();
        $this->rolVendedor = Rol::factory()->create(['nombre' => 'Vendedor']);
        $this->administrador = User::factory()->for($this->rolAdministrador, 'rol')
            ->for(Empleado::factory()->state(['nombre' => 'Ana', 'paterno' => 'Admin', 'materno' => null, 'ci' => '1000001']), 'empleado')
            ->create(['login' => 'ana']);
    }

    public function test_the_list_shows_each_employee_with_account_and_access(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $this->cuenta($carla, 'carla', $this->rolVendedor);
        $this->empleado('Pedro', 'Mamani', '3000003');
        $luis = $this->empleado('Luis', 'Torrez', '4000004', 'INACTIVO');
        $this->cuenta($luis, 'luis', $this->rolVendedor);

        $this->actingAs($this->administrador)->get(route('personal.index'))->assertOk()->assertViewIs('personal.index')
            ->assertSee('<a href="'.route('personal.index').'" class="admin-nav-link is-current"', false)
            ->assertSeeInOrder(['Ana Admin', '1000001', 'ana', 'Administrador', 'Cuenta habilitada',
                'Carla Quispe', '2000002', 'carla', 'Vendedor', 'Cuenta habilitada',
                'Luis Torrez', 'Inactivo', '4000004', 'luis', 'Vendedor', 'Empleado inactivo',
                'Pedro Mamani', '3000003', 'Sin cuenta']);

        $this->get(route('personal.index', ['buscar' => 'CARLA']))->assertOk()->assertSee('Carla Quispe')->assertDontSee('Pedro Mamani');
        $this->get(route('personal.index', ['buscar' => '3000003']))->assertOk()->assertSee('Pedro Mamani')->assertDontSee('Carla Quispe');
        $this->get(route('personal.index', ['estado' => 'INACTIVO']))->assertOk()->assertSee('Luis Torrez')->assertDontSee('Carla Quispe');
        $this->get(route('personal.index', ['estado' => 'OTRO']))->assertSessionHasErrors(['estado' => 'Elige un estado de la lista.']);
    }

    public function test_an_administrator_registers_an_active_employee(): void
    {
        $this->actingAs($this->administrador)->get(route('personal.create'))->assertOk()->assertSee('Registrar empleado')->assertDontSee('name="estado"', false);

        $response = $this->post(route('personal.store'), ['nombre' => '  Rosa ', 'paterno' => '', 'materno' => 'Choque', 'ci' => ' 5000005 LP ',
            'telefono' => '71234567', 'direccion' => '', 'sueldo' => '3500.5', 'fecha_contratacion' => '2026-12-01']);

        $empleado = Empleado::query()->where('ci', '5000005 LP')->firstOrFail();
        $response->assertRedirect(route('personal.show', $empleado))->assertSessionHas('status', 'Empleado registrado. Si va a usar el sistema, créale una cuenta de usuario abajo.');
        $this->assertSame(['Rosa', null, 'Choque', '71234567', null, '3500.5000', '2026-12-01', 'ACTIVO'],
            [$empleado->nombre, $empleado->paterno, $empleado->materno, $empleado->telefono, $empleado->direccion, (string) DB::table('empleado')->where('id_empleado', $empleado->getKey())->value('sueldo'),
                $empleado->fecha_contratacion->toDateString(), $empleado->estado]);
        $this->get(route('personal.show', $empleado))->assertOk()
            ->assertSeeInOrder(['Rosa Choque', 'Datos del empleado', 'Sueldo mensual Bs', '3500.50', '01/12/2026', 'Cuenta para iniciar sesión', 'Sin cuenta', 'Crear cuenta'])
            ->assertSee('Vendedor puede vender, cobrar y consultar sus comprobantes.');
    }

    public function test_un_cargo_nuevo_se_asigna_a_un_empleado_y_se_puede_reutilizar(): void
    {
        $this->actingAs($this->administrador);
        $this->get(route('personal.index'))->assertOk()->assertSee('Registrar un cargo nuevo');
        $this->post(route('personal.store'), ['nombre' => 'Luisa', 'paterno' => 'Prueba', 'ci' => '8000008',
            'sueldo' => '3500', 'fecha_contratacion' => '2026-12-01'])->assertSessionHasNoErrors();
        $empleada = Empleado::query()->where('ci', '8000008')->sole();
        $this->post(route('personal.cargos.store'), ['nombre_cargo' => '  Auxiliar   de farmacia ', 'empleado' => $empleada->getKey()])
            ->assertRedirect(route('personal.show', $empleada))->assertSessionHasNoErrors();
        $rol = Rol::query()->where('nombre', 'Auxiliar de farmacia')->sole();
        $this->get(route('personal.show', $empleada))->assertOk()->assertSee('value="'.$rol->getKey().'" selected', false);
        $this->assertNull($empleada->usuario);

        $this->post(route('personal.cuenta.store', $empleada), ['login' => 'luisa.prueba', 'id_rol' => $rol->getKey(),
            'password' => 'clavePrueba123', 'password_confirmation' => 'clavePrueba123'])->assertSessionHasNoErrors();
        $cuenta = $empleada->refresh()->usuario;
        $this->assertTrue($cuenta->rol->is($rol));
        $this->assertFalse($cuenta->isAdministrator());
        $this->post(route('personal.cargos.store'), ['nombre_cargo' => 'Encargado de turno'])->assertRedirect(route('personal.index'));
        $otroCargo = Rol::query()->where('nombre', 'Encargado de turno')->sole();
        $this->patch(route('personal.cuenta.update', $empleada), ['id_rol' => $otroCargo->getKey()])->assertSessionHasNoErrors();
        $this->assertTrue($cuenta->refresh()->rol->is($otroCargo));
        $this->assertTrue($this->administrador->refresh()->isAdministrator());
        $this->actingAs($cuenta)->get(route('personal.index'))->assertForbidden();
    }

    public function test_el_alta_de_cargo_rechaza_duplicados_inactivos_y_campos_de_acceso(): void
    {
        $this->actingAs($this->administrador);
        Rol::factory()->create(['nombre' => 'Auxiliar', 'estado' => 'INACTIVO']);
        foreach (['', str_repeat('a', 256), ' administrador ', 'Auxiliar', 'veNDEdor'] as $nombre) {
            $this->post(route('personal.cargos.store'), ['nombre_cargo' => $nombre])->assertSessionHasErrors('nombre_cargo');
        }
        $this->post(route('personal.cargos.store'), ['nombre_cargo' => 'Nuevo', 'estado' => 'ACTIVO'])->assertSessionHasErrors('estado');
        $this->post(route('personal.cargos.store'), ['nombre_cargo' => 'Nuevo', 'empleado' => 99999])->assertSessionHasErrors('empleado');
        $this->assertSame(3, Rol::query()->count());
    }

    public function test_employee_data_is_validated_in_spanish(): void
    {
        $this->actingAs($this->administrador);
        $base = ['nombre' => 'Rosa', 'paterno' => 'Choque', 'materno' => '', 'ci' => '5000005', 'telefono' => '', 'direccion' => '', 'sueldo' => '3500', 'fecha_contratacion' => '2026-12-01'];

        $this->post(route('personal.store'), ['paterno' => '', 'materno' => ''] + $base)
            ->assertSessionHasErrors(['paterno' => 'Registra al menos un apellido: paterno o materno.']);
        $this->post(route('personal.store'), ['ci' => ' 1000001 '] + $base)->assertSessionHasErrors(['ci' => 'Ya existe un empleado con este CI.']);
        foreach (['-1', '1e3', '12.12345', '3500,50', ''] as $sueldo) {
            $this->post(route('personal.store'), ['sueldo' => $sueldo] + $base)->assertSessionHasErrors('sueldo');
        }
        $this->post(route('personal.store'), ['fecha_contratacion' => '2026-12-08'] + $base)
            ->assertSessionHasErrors(['fecha_contratacion' => 'La fecha de contratación no puede ser posterior a hoy.']);
        $this->post(route('personal.store'), ['estado' => 'INACTIVO'] + $base)->assertSessionHasErrors(['estado' => 'El empleado nuevo se registra activo.']);
        $this->post(route('personal.store'), ['id_empleado' => '9'] + $base)->assertSessionHasErrors('id_empleado');

        $this->assertSame(1, Empleado::query()->count());
    }

    public function test_an_administrator_edits_and_deactivates_another_employee(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $this->cuenta($carla, 'carla', $this->rolVendedor);

        $this->actingAs($this->administrador)->get(route('personal.edit', $carla))->assertOk()->assertSee('3500.00')->assertSee('value="2026-01-01"', false);
        $this->patch(route('personal.update', $carla), ['nombre' => 'Carla', 'paterno' => 'Quispe', 'materno' => 'Lima', 'ci' => '2000002',
            'telefono' => '', 'direccion' => 'Av. Busch 10', 'sueldo' => '4100.25', 'fecha_contratacion' => '2026-01-01', 'estado' => 'INACTIVO'])
            ->assertRedirect(route('personal.show', $carla))->assertSessionHas('status', 'Datos del empleado actualizados.');

        $carla->refresh();
        $this->assertSame(['Lima', 'Av. Busch 10', '4100.2500', 'INACTIVO'], [$carla->materno, $carla->direccion, $carla->sueldo, $carla->estado]);
        $this->get(route('personal.show', $carla))->assertOk()->assertSee('Empleado inactivo');
        $this->assertFalse(User::query()->where('login', 'carla')->firstOrFail()->isActive());
    }

    public function test_an_administrator_cannot_deactivate_their_own_employee_record(): void
    {
        $propio = $this->administrador->empleado;

        $this->actingAs($this->administrador)->get(route('personal.edit', $propio))->assertOk()->assertSee('Es tu propio registro: no puedes desactivarlo.');
        $this->from(route('personal.edit', $propio))->patch(route('personal.update', $propio), ['nombre' => 'Ana', 'paterno' => 'Admin', 'materno' => '',
            'ci' => '1000001', 'telefono' => '', 'direccion' => '', 'sueldo' => '5000', 'fecha_contratacion' => '2026-01-01', 'estado' => 'INACTIVO'])
            ->assertRedirect(route('personal.edit', $propio))
            ->assertSessionHasErrors(['estado' => 'No puedes desactivar tu propio registro de empleado: perderías el acceso al sistema.']);

        $this->assertSame('ACTIVO', $propio->refresh()->estado);
    }

    public function test_an_administrator_creates_an_account_that_can_sign_in(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');

        $this->actingAs($this->administrador)->post(route('personal.cuenta.store', $carla), ['login' => '  Carla.Q ', 'id_rol' => $this->rolVendedor->getKey(),
            'password' => 'farmacia2026', 'password_confirmation' => 'farmacia2026'])
            ->assertRedirect(route('personal.show', $carla))
            ->assertSessionHas('status', 'Cuenta creada. Entrega el usuario y la contraseña al empleado en persona; podrá cambiar la contraseña desde su cuenta.');

        $cuenta = User::query()->where('id_empleado', $carla->getKey())->firstOrFail();
        $this->assertSame(['carla.q', 'ACTIVO', (string) $this->rolVendedor->getKey(), '2026-12-07'],
            [$cuenta->login, $cuenta->estado, (string) $cuenta->id_rol, $cuenta->fecha_creacion->timezone('America/La_Paz')->toDateString()]);
        $this->assertTrue(Hash::check('farmacia2026', $cuenta->password));
        $this->get(route('personal.show', $carla))->assertOk()->assertSeeInOrder(['Cuenta habilitada', 'carla.q', 'Vendedor', 'ACTIVO', 'Cambiar cargo', 'Desactivar cuenta', 'Restablecer contraseña']);

        $this->post(route('logout'));
        $this->post(route('login.store'), ['login' => 'CARLA.Q', 'password' => 'farmacia2026'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($cuenta);
    }

    public function test_an_email_can_be_the_user_name_like_the_initial_administrator(): void
    {
        $vlad = $this->empleado('Vladimir', 'Aiza', '7000007');

        $this->actingAs($this->administrador)->get(route('personal.show', $vlad))->assertOk()
            ->assertSee('Un nombre como carla.quispe o un correo como carla@gmail.com.')->assertSee('id="login" name="login" type="text" maxlength="255"', false);
        $this->post(route('personal.cuenta.store', $vlad), ['login' => ' Vlad@Gmail.com ', 'id_rol' => $this->rolAdministrador->getKey(),
            'password' => 'farmacia2026', 'password_confirmation' => 'farmacia2026'])->assertSessionHasNoErrors()->assertRedirect(route('personal.show', $vlad));
        $this->assertSame('vlad@gmail.com', User::query()->where('id_empleado', $vlad->getKey())->value('login'));
        $this->post(route('personal.cuenta.store', $this->empleado('Otro', 'Aiza', '7000008')), ['login' => 'VLAD@gmail.com', 'id_rol' => $this->rolVendedor->getKey(),
            'password' => 'farmacia2026', 'password_confirmation' => 'farmacia2026'])->assertSessionHasErrors(['login' => 'Este nombre de usuario ya está en uso. Elige otro.']);

        $this->post(route('logout'));
        $this->post(route('login.store'), ['login' => 'VLAD@gmail.com', 'password' => 'farmacia2026'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_account_creation_rules(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $inactivo = $this->empleado('Luis', 'Torrez', '4000004', 'INACTIVO');
        $rolInactivo = Rol::factory()->inactive()->create(['nombre' => 'Cajero']);
        $datos = ['login' => 'carla', 'id_rol' => $this->rolVendedor->getKey(), 'password' => 'farmacia2026', 'password_confirmation' => 'farmacia2026'];
        $this->actingAs($this->administrador);

        $this->post(route('personal.cuenta.store', $carla), ['login' => 'ANA'] + $datos)->assertSessionHasErrors(['login' => 'Este nombre de usuario ya está en uso. Elige otro.']);
        foreach (['ab', 'josé', 'con espacio', '.punto', str_repeat('a', 51), 'vlad@', '@gmail.com', 'vlad @gmail.com', 'josé@gmail.com'] as $login) {
            $this->post(route('personal.cuenta.store', $carla), ['login' => $login] + $datos)->assertSessionHasErrors(['login' => 'Escribe un nombre de usuario de 3 a 50 caracteres (letras sin tilde, números, punto, guion o guion bajo) o un correo electrónico válido, sin espacios.']);
        }
        $this->post(route('personal.cuenta.store', $carla), ['id_rol' => $rolInactivo->getKey()] + $datos)->assertSessionHasErrors(['id_rol' => 'Elige un rol activo de la lista.']);
        $this->post(route('personal.cuenta.store', $inactivo), $datos)->assertSessionHasErrors(['login' => 'Activa al empleado antes de crearle una cuenta.']);
        $this->post(route('personal.cuenta.store', $carla), ['password' => 'farmacia', 'password_confirmation' => 'farmacia'] + $datos)
            ->assertSessionHasErrors(['password' => 'La contraseña debe tener al menos una letra y un número.']);
        $this->post(route('personal.cuenta.store', $carla), ['password' => 'abc123', 'password_confirmation' => 'abc123'] + $datos)
            ->assertSessionHasErrors(['password' => 'La contraseña debe tener al menos 8 caracteres.']);
        $this->post(route('personal.cuenta.store', $carla), ['password_confirmation' => 'otra2026x'] + $datos)
            ->assertSessionHasErrors(['password' => 'Las dos contraseñas nuevas no coinciden.']);
        $larga = str_repeat('ñ', 36).'1';
        $this->post(route('personal.cuenta.store', $carla), ['password' => $larga, 'password_confirmation' => $larga] + $datos)
            ->assertSessionHasErrors(['password' => 'La contraseña admite como máximo 72 caracteres (la ñ y las letras con tilde cuentan doble).']);
        $this->post(route('personal.cuenta.store', $carla), ['estado' => 'ACTIVO'] + $datos)->assertSessionHasErrors('estado');
        $this->assertSame(0, User::query()->where('id_empleado', $carla->getKey())->count());

        $this->post(route('personal.cuenta.store', $carla), $datos)->assertSessionHasNoErrors();
        $this->post(route('personal.cuenta.store', $carla), ['login' => 'carla2'] + $datos)->assertSessionHasErrors(['login' => 'Este empleado ya tiene una cuenta de usuario.']);
        $this->assertSame(1, User::query()->where('id_empleado', $carla->getKey())->count());
    }

    public function test_an_administrator_changes_role_and_state_of_another_account(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $cuenta = $this->cuenta($carla, 'carla', $this->rolVendedor);
        $this->actingAs($this->administrador);

        $this->patch(route('personal.cuenta.update', $carla), ['id_rol' => $this->rolAdministrador->getKey()])
            ->assertRedirect(route('personal.show', $carla))->assertSessionHas('status', 'Rol actualizado. Se aplica desde la siguiente página que abra el empleado.');
        $this->assertTrue($cuenta->refresh()->isAdministrator());

        $this->patch(route('personal.cuenta.update', $carla), ['estado' => 'INACTIVO'])->assertSessionHas('status',
            'Cuenta desactivada. No podrá ingresar hasta que la actives; si tenía la sesión abierta, se cierra en su siguiente acción.');
        $this->assertSame('INACTIVO', $cuenta->refresh()->estado);
        $this->get(route('personal.show', $carla))->assertOk()->assertSeeInOrder(['Cuenta desactivada', 'Activar cuenta', 'Confirmar activación']);
        $this->patch(route('personal.cuenta.update', $carla), ['estado' => 'INACTIVO'])->assertSessionHasErrors(['estado' => 'La cuenta ya está desactivada.']);
        $this->patch(route('personal.cuenta.update', $carla), ['id_rol' => 999])->assertSessionHasErrors(['id_rol' => 'Elige un rol activo de la lista.']);
        $this->patch(route('personal.cuenta.update', $carla), ['id_rol' => $this->rolVendedor->getKey(), 'estado' => 'ACTIVO'])->assertSessionHasErrors('id_rol');

        $this->actingAs($cuenta->refresh())->get(route('cuenta.contrasena.edit'))->assertRedirectToRoute('login');
        $this->actingAs($this->administrador)->patch(route('personal.cuenta.update', $carla), ['estado' => 'ACTIVO'])->assertSessionHas('status', 'Cuenta activada.');
        $this->assertTrue($cuenta->refresh()->isActive());
    }

    public function test_an_administrator_cannot_change_their_own_account(): void
    {
        $propio = $this->administrador->empleado;
        $this->actingAs($this->administrador);

        $this->get(route('personal.show', $propio))->assertOk()->assertSee('Es tu propia cuenta.')->assertSee(route('cuenta.contrasena.edit'))
            ->assertDontSee('Cambiar cargo')->assertDontSee('Desactivar cuenta')->assertDontSee('Restablecer contraseña');
        $this->patch(route('personal.cuenta.update', $propio), ['id_rol' => $this->rolVendedor->getKey()])
            ->assertSessionHasErrors(['cuenta' => 'No puedes cambiar tu propio rol. Pide a otro administrador que lo haga.']);
        $this->patch(route('personal.cuenta.update', $propio), ['estado' => 'INACTIVO'])->assertSessionHasErrors(['cuenta' => 'No puedes desactivar tu propia cuenta.']);
        $this->patch(route('personal.cuenta.contrasena', $propio), ['password' => 'nueva2026x', 'password_confirmation' => 'nueva2026x'])
            ->assertSessionHasErrors(['cuenta' => 'Para cambiar tu propia contraseña usa «Cambiar mi contraseña»: ahí se pide la contraseña actual.']);

        $this->administrador->refresh();
        $this->assertTrue($this->administrador->isActive() && $this->administrador->isAdministrator());
        $this->assertTrue(Hash::check('password', $this->administrador->password));
    }

    public function test_an_administrator_whose_access_was_removed_cannot_keep_acting(): void
    {
        $segundo = $this->cuenta($this->empleado('Beto', 'Rojas', '6000006'), 'beto', $this->rolAdministrador);
        $copiaVieja = User::query()->with(['empleado', 'rol'])->findOrFail($segundo->getKey());

        app(PersonalAdministracionService::class)->cambiarEstadoCuenta($segundo->id_empleado, 'INACTIVO', $this->administrador);

        $this->assertTrue($copiaVieja->isActive());
        try {
            app(PersonalAdministracionService::class)->cambiarEstadoCuenta($this->administrador->id_empleado, 'INACTIVO', $copiaVieja);
            $this->fail('Una cuenta desactivada no debería poder cambiar otras cuentas.');
        } catch (AuthorizationException) {
            $this->assertSame('ACTIVO', $this->administrador->refresh()->estado);
        }
        $this->actingAs($segundo->refresh())->get(route('personal.index'))->assertRedirectToRoute('login');
    }

    public function test_an_administrator_resets_another_password_and_closes_its_sessions(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $cuenta = $this->cuenta($carla, 'carla', $this->rolVendedor);
        Schema::create('sessions', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        DB::table('sessions')->insert([['id' => 'sesion-carla', 'user_id' => $cuenta->getKey(), 'payload' => '', 'last_activity' => now()->timestamp],
            ['id' => 'sesion-ana', 'user_id' => $this->administrador->getKey(), 'payload' => '', 'last_activity' => now()->timestamp]]);
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);

        $this->actingAs($this->administrador)->patch(route('personal.cuenta.contrasena', $carla), ['password' => 'nueva2026x', 'password_confirmation' => 'nueva2026x'])
            ->assertRedirect(route('personal.show', $carla))
            ->assertSessionHas('status', 'Contraseña restablecida. Entrégala al empleado en persona; podrá cambiarla desde su cuenta.');

        $cuenta->refresh();
        $this->assertTrue(Hash::check('nueva2026x', $cuenta->password));
        $this->assertFalse(Hash::check('password', $cuenta->password));
        $this->assertFalse(DB::table('sessions')->where('id', 'sesion-carla')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'sesion-ana')->exists());
    }

    public function test_a_missing_account_or_employee_is_reported(): void
    {
        $pedro = $this->empleado('Pedro', 'Mamani', '3000003');
        $this->actingAs($this->administrador);

        $this->patch(route('personal.cuenta.update', $pedro), ['estado' => 'INACTIVO'])->assertSessionHasErrors(['cuenta' => 'Este empleado todavía no tiene una cuenta de usuario.']);
        $this->get('/personal/999')->assertNotFound();
        $this->get('/personal/abc')->assertNotFound();
        $this->patch('/personal/999/cuenta', ['estado' => 'INACTIVO'])->assertNotFound();
    }

    public function test_only_active_administrators_manage_personnel(): void
    {
        $carla = $this->empleado('Carla', 'Quispe', '2000002');
        $vendedor = $this->cuenta($carla, 'carla', $this->rolVendedor);
        $id = $carla->getKey();
        $rutas = [['GET', '/personal'], ['GET', '/personal/nuevo'], ['POST', '/personal'], ['GET', "/personal/{$id}"], ['GET', "/personal/{$id}/editar"],
            ['PATCH', "/personal/{$id}"], ['POST', "/personal/{$id}/cuenta"], ['PATCH', "/personal/{$id}/cuenta"], ['PATCH', "/personal/{$id}/cuenta/contrasena"]];

        $rutas[] = ['POST', '/personal/cargos'];
        foreach ($rutas as [$metodo, $ruta]) {
            $this->call($metodo, $ruta)->assertRedirectToRoute('login');
        }
        $this->actingAs($vendedor);
        foreach ($rutas as [$metodo, $ruta]) {
            $this->call($metodo, $ruta)->assertForbidden();
        }
        $this->get(route('cuenta.contrasena.edit'))->assertOk()->assertDontSee('Navegación principal')->assertDontSee('Personal</a>', false);
    }

    #[TestWith(['POST', '/personal/cargos'])]
    #[TestWith(['POST', '/personal'])]
    #[TestWith(['PATCH', '/personal/1'])]
    #[TestWith(['POST', '/personal/1/cuenta'])]
    #[TestWith(['PATCH', '/personal/1/cuenta'])]
    #[TestWith(['PATCH', '/personal/1/cuenta/contrasena'])]
    #[TestWith(['PATCH', '/cuenta/contrasena'])]
    public function test_every_write_endpoint_rejects_missing_csrf(string $metodo, string $ruta): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->actingAs($this->administrador)->call($metodo, $ruta)->assertStatus(419);
    }

    private function empleado(string $nombre, string $paterno, string $ci, string $estado = 'ACTIVO'): Empleado
    {
        return Empleado::factory()->create(['nombre' => $nombre, 'paterno' => $paterno, 'materno' => null, 'ci' => $ci, 'estado' => $estado,
            'telefono' => null, 'direccion' => null, 'sueldo' => '3500.0000', 'fecha_contratacion' => '2026-01-01']);
    }

    private function cuenta(Empleado $empleado, string $login, Rol $rol): User
    {
        return User::factory()->for($empleado, 'empleado')->for($rol, 'rol')->create(['login' => $login]);
    }
}
