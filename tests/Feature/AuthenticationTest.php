<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use EsquemaCanitoSqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
    }

    public function test_visitors_can_view_the_spanish_login_form(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk()
            ->assertViewIs('auth.login')
            ->assertSee('Bienvenido de nuevo')
            ->assertSee('Usuario')
            ->assertSee('Contraseña')
            ->assertDontSee('Recordarme')
            ->assertDontSee('¿Olvidaste tu contraseña?');
    }

    public function test_active_users_can_log_in_with_a_normalized_login_and_a_new_session_id(): void
    {
        $user = User::factory()->create(['login' => 'admin.canito']);
        $this->get(route('login'));
        $sessionId = session()->getId();

        $response = $this->post(route('login.store'), [
            'login' => '  ADMIN.CANITO  ',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('dashboard')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($sessionId, session()->getId());
    }

    public function test_invalid_credentials_are_rejected_without_flashing_the_password(): void
    {
        $user = User::factory()->create();

        $response = $this->from(route('login'))->post(route('login.store'), [
            'login' => $user->login,
            'password' => 'incorrect-password',
        ]);

        $response->assertRedirectToRoute('login')
            ->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.'])
            ->assertSessionHasInput('login', $user->login)
            ->assertSessionMissing('_old_input.password');
        $this->assertGuest();
    }

    public function test_unknown_accounts_receive_the_same_credentials_error(): void
    {
        $response = $this->from(route('login'))->post(route('login.store'), [
            'login' => 'missing@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('login')
            ->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    public function test_login_and_password_are_required(): void
    {
        $response = $this->from(route('login'))->post(route('login.store'), []);

        $response->assertRedirectToRoute('login')->assertSessionHasErrors([
            'login' => 'Ingresa tu usuario.',
            'password' => 'Ingresa tu contraseña.',
        ]);
        $this->assertGuest();
    }

    #[TestWith(['login', '   ', 'Ingresa tu usuario.'])]
    #[TestWith(['login', ['array@example.com'], 'Ingresa un usuario válido.'])]
    #[TestWith(['password', ['invalid'], 'Ingresa una contraseña válida.'])]
    public function test_invalid_inputs_receive_spanish_validation_errors(string $field, mixed $value, string $message): void
    {
        $payload = ['login' => 'admin@example.com', 'password' => 'password'];
        $payload[$field] = $value;

        $response = $this->followingRedirects()->from(route('login'))->post(route('login.store'), $payload);

        $response->assertOk()->assertSee($message);
        $this->assertGuest();
    }

    public function test_oversized_passwords_are_rejected_before_authentication(): void
    {
        $response = $this->post(route('login.store'), [
            'login' => 'admin@example.com',
            'password' => str_repeat('a', 4097),
        ]);

        $response->assertSessionHasErrors(['password' => 'La contraseña es demasiado larga.']);
        $this->assertGuest();
    }

    public function test_inactive_users_cannot_log_in(): void
    {
        $user = User::factory()->inactive()->create();

        $response = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $response->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    public function test_users_with_inactive_employees_cannot_log_in(): void
    {
        $user = User::factory()->for(Empleado::factory()->inactive(), 'empleado')->create();

        $response = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $response->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    public function test_users_with_inactive_roles_cannot_log_in(): void
    {
        $user = User::factory()->for(Rol::factory()->administrator()->inactive(), 'rol')->create();

        $response = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $response->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        $this->assertGuest();
    }

    public function test_five_failed_attempts_block_even_a_correct_password_until_the_cooldown_expires(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->failLoginAttempts($user, 5);

        $blocked = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $blocked->assertSessionHasErrors([
            'login' => 'Demasiados intentos. Inténtalo de nuevo en 60 segundos.',
        ]);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $allowed = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $allowed->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_lockout_does_not_block_another_login_from_the_same_ip(): void
    {
        $this->freezeTime();
        $blockedUser = User::factory()->create();
        $otherUser = User::factory()->create();
        $this->failLoginAttempts($blockedUser, 5);

        $response = $this->post(route('login.store'), ['login' => $otherUser->login, 'password' => 'password']);

        $response->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($otherUser);
    }

    public function test_the_lockout_does_not_block_the_same_login_from_another_ip(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2']);
        $this->failLoginAttempts($user, 5);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.3'])
            ->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $response->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_successful_login_clears_previous_failed_attempts(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->failLoginAttempts($user, 4);
        $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password'])
            ->assertRedirectToRoute('dashboard');
        $this->post(route('logout'));
        $this->failLoginAttempts($user, 1);

        $response = $this->post(route('login.store'), ['login' => $user->login, 'password' => 'password']);

        $response->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_remember_me_is_rejected_without_authenticating(): void
    {
        $response = $this->post(route('login.store'), [
            'login' => 'admin.canito',
            'password' => 'password',
            'remember' => '1',
        ]);

        $response->assertSessionHasErrors([
            'remember' => 'La opción Recordarme no está disponible.',
        ])->assertCookieMissing(Auth::guard()->getRecallerName());
        $this->assertGuest();
    }

    public function test_logout_invalidates_the_session_without_a_remember_token(): void
    {
        $user = User::factory()->create();
        $loginResponse = $this->post(route('login.store'), [
            'login' => $user->login,
            'password' => 'password',
        ]);
        $loginResponse->assertCookieMissing(Auth::guard()->getRecallerName());
        session()->put('private_marker', 'private');
        $sessionId = session()->getId();
        $csrfToken = session()->token();

        $response = $this->post(route('logout'));

        $response->assertRedirectToRoute('login')
            ->assertSessionHas('status', 'Has cerrado sesión correctamente.')
            ->assertSessionMissing('private_marker');
        $this->assertGuest();
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNotSame($csrfToken, session()->token());
        $this->assertNull($user->fresh()->getAttributes()['remember_token'] ?? null);
    }

    #[TestWith(['GET'])]
    #[TestWith(['POST'])]
    public function test_authenticated_users_are_redirected_away_from_login(string $method): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->call($method, route('login'));

        $response->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_un_vendedor_inicia_sesion_en_su_pantalla_aunque_antes_abriera_personal(): void
    {
        $vendedor = User::factory()->for(Rol::factory()->state(['nombre' => 'vendedor']), 'rol')->create();
        $this->get(route('personal.index'))->assertRedirectToRoute('login');
        $this->post(route('login.store'), ['login' => $vendedor->login, 'password' => 'password'])
            ->assertRedirectToRoute('dashboard');
        $this->get(route('dashboard'))->assertOk()->assertSee('Mis ventas y comprobantes');
        $this->get(route('personal.index'))->assertForbidden();
        $this->get(route('cuenta.contrasena.edit'))->assertOk();
    }

    public function test_forged_role_fields_cannot_promote_an_account(): void
    {
        $user = User::factory()->for(Rol::factory(), 'rol')->create();
        $originalRole = $user->id_rol;

        $this->post(route('login.store'), [
            'login' => $user->login,
            'password' => 'password',
            'id_rol' => 999,
            'role' => 'Administrador',
            'estado' => 'ACTIVO',
        ])->assertRedirectToRoute('dashboard');

        $this->assertDatabaseHas('usuario', ['id_usuario' => $user->getKey(), 'id_rol' => $originalRole]);
        $this->get(route('dashboard'))->assertOk()->assertViewIs('cuenta.inicio');
        $this->get(route('personal.index'))->assertForbidden();
    }

    private function failLoginAttempts(User $user, int $attempts): void
    {
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $this->post(route('login.store'), [
                'login' => $user->login,
                'password' => 'incorrect-password',
            ])->assertSessionHasErrors(['login' => 'El usuario o la contraseña son incorrectos.']);
        }
    }
}
