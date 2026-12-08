<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use App\Services\PanelResumenService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthenticationWithoutDatabaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'array', 'cache.default' => 'array']);

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static function (array $config, string $name): MySqlConnection {
                return new MySqlConnection(
                    static fn () => throw new LogicException('Estas pruebas no permiten conexiones a bases de datos.'),
                    'auth_offline',
                    '',
                    ['driver' => 'mysql', 'name' => $name],
                );
            });
        }
    }

    public function test_login_form_uses_a_username_without_remember_me(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()->assertViewIs('auth.login')
            ->assertSee('Usuario')
            ->assertSee('name="login"', escape: false)
            ->assertDontSee('name="email"', escape: false)
            ->assertDontSee('name="remember"', escape: false)
            ->assertDontSee('Recordarme');
    }

    public function test_a_normalized_username_authenticates_by_primary_key_without_a_persistent_cookie(): void
    {
        $user = $this->makeUser();
        $this->useMemoryProvider($user);
        $this->get(route('login'));
        $sessionId = session()->getId();

        $response = $this->post(route('login.store'), [
            'login' => '  ADMIN.CANITO  ',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('dashboard')->assertSessionHasNoErrors()
            ->assertCookieMissing(Auth::guard()->getRecallerName());
        $this->assertAuthenticatedAs($user);
        $this->assertSame(42, session(Auth::guard()->getName()));
        $this->assertNotSame($sessionId, session()->getId());
    }

    public function test_a_wrong_password_does_not_authenticate_or_get_flashed(): void
    {
        $user = $this->makeUser();
        $this->useMemoryProvider($user);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'login' => 'admin.canito',
            'password' => 'incorrect-password',
        ]);

        $response->assertRedirectToRoute('login')
            ->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.'])
            ->assertSessionHasInput('login', 'admin.canito')
            ->assertSessionMissingInput('password');
        $this->assertGuest();
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_account_components_cannot_authenticate(string $component): void
    {
        $user = $this->makeUser();
        $accounts = ['usuario' => $user, 'empleado' => $user->empleado, 'rol' => $user->rol];
        $accounts[$component]->estado = 'INACTIVO';
        $this->useMemoryProvider($user);

        $response = $this->post(route('login.store'), [
            'login' => 'admin.canito',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    public function test_an_account_without_its_employee_cannot_authenticate(): void
    {
        $user = $this->makeUser()->setRelation('empleado', null);
        $this->useMemoryProvider($user);

        $response = $this->post(route('login.store'), [
            'login' => 'admin.canito',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    #[TestWith(['login', ['unexpected'], 'Ingresa un usuario válido.'])]
    #[TestWith(['password', ['unexpected'], 'Ingresa una contraseña válida.'])]
    #[TestWith(['remember', '1', 'La opción Recordarme no está disponible.'])]
    public function test_invalid_inputs_are_rejected_before_any_account_lookup(string $field, mixed $value, string $message): void
    {
        $payload = ['login' => 'admin.canito', 'password' => 'password'];
        $payload[$field] = $value;

        $response = $this->post(route('login.store'), $payload);

        $response->assertSessionHasErrors([$field => $message])
            ->assertCookieMissing(Auth::guard()->getRecallerName());
        $this->assertGuest();
    }

    public function test_login_and_password_are_required_instead_of_an_email_field(): void
    {
        $response = $this->post(route('login.store'), ['email' => 'admin@example.com']);

        $response->assertSessionHasErrors([
            'login' => 'Ingresa tu usuario.',
            'password' => 'Ingresa tu contraseña.',
        ]);
        $this->assertGuest();
    }

    public function test_an_oversized_username_is_rejected_before_authentication(): void
    {
        $response = $this->post(route('login.store'), [
            'login' => str_repeat('a', 256),
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['login' => 'El usuario no debe superar los 255 caracteres.']);
    }

    public function test_five_failed_attempts_block_a_correct_password_until_the_cooldown_expires(): void
    {
        $this->freezeTime();
        $user = $this->makeUser();
        $this->useMemoryProvider($user);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['login' => 'admin.canito', 'password' => 'incorrect-password'])
                ->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        }

        $this->post(route('login.store'), ['login' => 'admin.canito', 'password' => 'password'])
            ->assertSessionHasErrors(['login' => 'Demasiados intentos. Inténtalo de nuevo en 60 segundos.']);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post(route('login.store'), ['login' => 'admin.canito', 'password' => 'password'])
            ->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_logout_invalidates_the_session_without_writing_a_remember_token(): void
    {
        $user = $this->makeUser();
        $this->useMemoryProvider($user);
        $this->post(route('login.store'), ['login' => 'admin.canito', 'password' => 'password'])
            ->assertRedirectToRoute('dashboard');
        session()->put('private_marker', 'private');
        $sessionId = session()->getId();
        $csrfToken = session()->token();

        $response = $this->post(route('logout'));

        $response->assertRedirectToRoute('login')
            ->assertSessionMissing('private_marker')
            ->assertSessionHas('status', 'Has cerrado sesión correctamente.');
        $this->assertGuest();
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNotSame($csrfToken, session()->token());
        $this->assertArrayNotHasKey('remember_token', $user->getAttributes());
    }

    public function test_the_model_hashes_passwords_and_uses_the_approved_table_and_identifier(): void
    {
        $user = $this->makeUser();
        $user->password = 'new-private-test-password';

        $this->assertSame('usuario', $user->getTable());
        $this->assertSame('id_usuario', $user->getAuthIdentifierName());
        $this->assertFalse($user->usesTimestamps());
        $this->assertTrue(Hash::check('new-private-test-password', $user->getAuthPassword()));
        $this->assertNotSame('new-private-test-password', $user->getAttributes()['password']);
        $this->assertArrayNotHasKey('password', $user->toArray());
    }

    public function test_disabled_remember_support_does_not_add_an_attribute(): void
    {
        $user = $this->makeUser();

        $user->setRememberToken('unapproved-token');

        $this->assertSame('', $user->getRememberTokenName());
        $this->assertNull($user->getRememberToken());
        $this->assertArrayNotHasKey('remember_token', $user->getAttributes());
    }

    public function test_a_legacy_remember_token_is_ignored_and_hidden(): void
    {
        $user = $this->makeUser();
        $user->setRawAttributes([...$user->getAttributes(), 'remember_token' => 'legacy-private-token'], true);

        $this->assertNull($user->getRememberToken());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }

    public function test_factories_use_approved_inactive_states_and_physical_tables(): void
    {
        $user = User::factory()->inactive()->make(['id_empleado' => 11, 'id_rol' => 7]);
        $employee = Empleado::factory()->inactive()->make();
        $role = Rol::factory()->inactive()->make();

        $this->assertSame('INACTIVO', $user->estado);
        $this->assertSame('INACTIVO', $employee->estado);
        $this->assertSame('INACTIVO', $role->estado);
        $this->assertSame('empleado', $employee->getTable());
        $this->assertSame('rol', $role->getTable());
        $this->assertArrayNotHasKey('remember_token', $user->getAttributes());
    }

    public function test_an_active_administrator_can_view_the_dashboard(): void
    {
        $user = $this->dashboardUser();
        $this->useEmptyPanelSummary();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewIs('dashboard')
            ->assertSee('admin.canito')
            ->assertSee('Usuario')
            ->assertSee('Cerrar sesión');
    }

    public function test_an_inactive_employee_ends_an_existing_session_with_a_login_error(): void
    {
        $user = $this->dashboardUser();
        $user->empleado->estado = 'INACTIVO';

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertRedirectToRoute('login')
            ->assertSessionHasErrors(['login' => 'Tu cuenta no está activa. Comunícate con el administrador.']);
        $this->assertGuest();
    }

    public function test_a_vendor_can_open_their_own_home(): void
    {
        $user = $this->dashboardUser();
        $user->rol->nombre = 'Vendedor';

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewIs('cuenta.inicio')->assertSee('Nueva venta');
    }

    private function makeUser(): User
    {
        $employee = Empleado::factory()->make(['id_empleado' => 11]);
        $role = Rol::factory()->administrator()->make(['id_rol' => 7]);
        $user = User::factory()->make([
            'id_usuario' => 42,
            'login' => 'admin.canito',
            'id_empleado' => 11,
            'id_rol' => 7,
        ]);

        return $user->setRelation('empleado', $employee)->setRelation('rol', $role);
    }

    private function useMemoryProvider(User $user): void
    {
        $provider = Mockery::mock(EloquentUserProvider::class, [$this->app['hash'], User::class])->makePartial();
        $provider->shouldReceive('retrieveByCredentials')
            ->withArgs(fn (array $credentials): bool => array_keys($credentials) === ['login', 'password']
                && $credentials['login'] === $user->login)
            ->andReturn($user);
        $provider->shouldReceive('retrieveById')->with(42)->andReturn($user);
        $provider->shouldNotReceive('updateRememberToken');
        $provider->shouldNotReceive('retrieveByToken');

        Auth::guard('web')->setProvider($provider);
    }

    /**
     * The panel summary reads sales and inventory; these tests only cover access, so it is replaced by an empty one.
     */
    private function useEmptyPanelSummary(): void
    {
        $panel = Mockery::mock(PanelResumenService::class);
        $panel->shouldReceive('resumen')->once()->andReturn([
            'hoy' => CarbonImmutable::parse('2026-12-07', 'America/La_Paz'),
            'ventas' => ['cantidad' => 0, 'total' => '0.0000', 'cobros' => []],
            'compras' => ['total' => 0, 'lista' => new Collection],
            'stockBajo' => ['total' => 0, 'lista' => []],
            'vencimientos' => ['tramos' => ['vencidos' => 0, 'hasta30' => 0, 'hasta60' => 0, 'hasta90' => 0], 'total' => 0, 'lista' => []],
        ]);
        $this->app->instance(PanelResumenService::class, $panel);
    }

    /**
     * Replace only the storage reload; activity checks and authorization remain real.
     */
    private function dashboardUser(): User
    {
        $record = $this->makeUser();
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes($record->getAttributes(), true);
        $user->setRelation('empleado', $record->empleado)->setRelation('rol', $record->rol);
        $user->shouldReceive('load')->with(['empleado', 'rol'])->once()->andReturnSelf();

        return $user;
    }
}
