<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use EsquemaCanitoSqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
    }

    public function test_visitors_cannot_access_the_administration_panel(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_active_administrators_can_view_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewIs('dashboard')
            ->assertSee($user->empleado->fullName())
            ->assertSee($user->login)
            ->assertSee('Administrador')
            ->assertSee('Cerrar sesión');
    }

    public function test_authenticated_users_are_redirected_from_home_to_the_panel(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertRedirectToRoute('dashboard');
    }

    public function test_non_administrators_receive_403(): void
    {
        $user = User::factory()->for(Rol::factory(), 'rol')->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertForbidden();
    }

    #[TestWith(['usuario', 'id_usuario'])]
    #[TestWith(['empleado', 'id_empleado'])]
    #[TestWith(['rol', 'id_rol'])]
    public function test_inactive_accounts_lose_access_even_with_an_existing_session(string $table, string $key): void
    {
        $user = User::factory()->create();
        DB::table($table)->where($key, $user->getAttribute($key))->update(['estado' => 'INACTIVO']);

        $response = $this->actingAs($user->fresh())->get(route('dashboard'));

        $response->assertRedirectToRoute('login')->assertSessionHasErrors([
            'login' => 'Tu cuenta no está activa. Comunícate con el administrador.',
        ]);
        $this->assertGuest();
    }

    public function test_the_panel_escapes_employee_names_and_logins(): void
    {
        $dangerousName = '<script>alert("name")</script>';
        $dangerousLogin = '<script>alert("email")</script>';
        $user = User::factory()->create(['login' => $dangerousLogin]);
        $user->empleado->update(['nombre' => $dangerousName]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee($dangerousName)
            ->assertSee($dangerousLogin)
            ->assertDontSee($dangerousName, escape: false)
            ->assertDontSee($dangerousLogin, escape: false);
    }
}
