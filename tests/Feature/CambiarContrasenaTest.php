<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

/**
 * Cambio de la contraseña propia desde «Tu cuenta». Solo actualiza `usuario.password`.
 * Corre en SQLite con el esquema del diccionario.
 */
class CambiarContrasenaTest extends TestCase
{
    use EsquemaCanitoSqlite;

    private User $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'America/La_Paz'));
        $this->usuario = User::factory()->create(['login' => 'ana']);
    }

    public function test_a_user_changes_their_own_password_and_signs_in_with_the_new_one(): void
    {
        $this->actingAs($this->usuario)->get(route('cuenta.contrasena.edit'))->assertOk()->assertViewIs('cuenta.contrasena')
            ->assertSeeInOrder(['TU CUENTA · ana', 'Cambiar contraseña', 'Contraseña actual', 'Contraseña nueva', 'Repite la contraseña nueva'])
            ->assertSee('autocomplete="current-password"', false)->assertSee('autocomplete="new-password"', false);

        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'Canito2026', 'password_confirmation' => 'Canito2026'])
            ->assertRedirect(route('cuenta.contrasena.edit'))->assertSessionHas('status', 'Contraseña actualizada. Úsala la próxima vez que inicies sesión.');

        $this->assertTrue(Hash::check('Canito2026', $this->usuario->refresh()->password));
        $this->post(route('logout'));
        $this->post(route('login.store'), ['login' => 'ana', 'password' => 'password'])->assertSessionHasErrors('login');
        $this->post(route('login.store'), ['login' => 'ana', 'password' => 'Canito2026'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->usuario);
    }

    public function test_the_current_password_is_required_and_failed_attempts_are_limited(): void
    {
        $this->actingAs($this->usuario);
        $datos = ['password' => 'Canito2026', 'password_confirmation' => 'Canito2026'];

        for ($intento = 1; $intento <= 5; $intento++) {
            $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'equivocada'] + $datos)
                ->assertSessionHasErrors(['password_actual' => 'La contraseña actual no es correcta.']);
        }
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password'] + $datos)->assertSessionHasErrors('password_actual');
        $this->assertStringStartsWith('Demasiados intentos con una contraseña actual incorrecta.', session('errors')->first('password_actual'));

        $this->assertTrue(Hash::check('password', $this->usuario->refresh()->password));
    }

    public function test_the_new_password_is_validated_in_spanish(): void
    {
        $this->actingAs($this->usuario);

        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'password', 'password_confirmation' => 'password'])
            ->assertSessionHasErrors(['password' => 'La contraseña debe tener al menos una letra y un número.']);
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'abc12', 'password_confirmation' => 'abc12'])
            ->assertSessionHasErrors(['password' => 'La contraseña debe tener al menos 8 caracteres.']);
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'Canito2026', 'password_confirmation' => 'Canito2027'])
            ->assertSessionHasErrors(['password' => 'Las dos contraseñas nuevas no coinciden.']);
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => '', 'password' => 'Canito2026'])
            ->assertSessionHasErrors(['password_actual' => 'Escribe tu contraseña actual.', 'password_confirmation' => 'Repite la nueva contraseña para confirmarla.']);
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'Canito2026', 'password_confirmation' => 'Canito2026', 'login' => 'otro'])
            ->assertSessionHasErrors('login');

        $this->usuario->forceFill(['password' => Hash::make('Canito2026')])->save();
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'Canito2026', 'password' => 'Canito2026', 'password_confirmation' => 'Canito2026'])
            ->assertSessionHasErrors(['password' => 'La nueva contraseña debe ser distinta de la actual.']);
        $this->assertSame('ana', $this->usuario->refresh()->login);
    }

    public function test_other_open_sessions_are_closed_when_sessions_are_stored_in_the_database(): void
    {
        $otro = User::factory()->create(['login' => 'beto']);
        Schema::create('sessions', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        DB::table('sessions')->insert([['id' => 'ana-en-otro-equipo', 'user_id' => $this->usuario->getKey(), 'payload' => '', 'last_activity' => 1],
            ['id' => 'sesion-de-beto', 'user_id' => $otro->getKey(), 'payload' => '', 'last_activity' => 1]]);
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);

        $this->actingAs($this->usuario)->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'Canito2026', 'password_confirmation' => 'Canito2026'])
            ->assertSessionHas('status', 'Contraseña actualizada. Úsala la próxima vez que inicies sesión. Si tenías la sesión abierta en otro equipo, se cerró.');

        $this->assertFalse(DB::table('sessions')->where('id', 'ana-en-otro-equipo')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'sesion-de-beto')->exists());
    }

    public function test_any_active_account_can_change_its_password_but_not_inactive_ones(): void
    {
        $this->get(route('cuenta.contrasena.edit'))->assertRedirectToRoute('login');
        $this->patch(route('cuenta.contrasena.update'))->assertRedirectToRoute('login');

        $vendedor = User::factory()->for(Rol::factory(), 'rol')->create(['login' => 'carla']);
        $this->actingAs($vendedor)->get(route('cuenta.contrasena.edit'))->assertOk()->assertDontSee('Navegación principal')->assertDontSee('Cancelar');
        $this->patch(route('cuenta.contrasena.update'), ['password_actual' => 'password', 'password' => 'Carla2026', 'password_confirmation' => 'Carla2026'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Carla2026', $vendedor->refresh()->password));

        $inactivo = User::factory()->for(Empleado::factory()->inactive(), 'empleado')->create(['login' => 'luis']);
        $this->actingAs($inactivo)->get(route('cuenta.contrasena.edit'))->assertRedirectToRoute('login');
    }

    public function test_the_panel_account_card_links_to_the_password_change(): void
    {
        $this->actingAs($this->usuario)->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['Tu cuenta', 'Usuario', 'ana', 'Rol de acceso', 'Contraseña', 'Cambiar contraseña'])
            ->assertSee(route('cuenta.contrasena.edit'));
    }
}
