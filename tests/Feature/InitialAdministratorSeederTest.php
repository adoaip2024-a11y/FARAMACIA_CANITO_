<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

class InitialAdministratorSeederTest extends TestCase
{
    use EsquemaCanitoSqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();

        config([
            'initial_admin.email' => 'admin@example.invalid',
            'initial_admin.password' => 'initial-test-password',
        ]);
    }

    public function test_installation_creates_the_linked_administrator_who_can_log_in(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->where('login', 'admin@example.invalid')->firstOrFail();
        $this->assertDatabaseHas('empleado', [
            'id_empleado' => $user->id_empleado,
            'nombre' => 'Administrador',
            'paterno' => 'Ejemplo',
            'materno' => 'Pruebas',
            'ci' => 'TESTADMIN01',
            'telefono' => '00000000',
            'direccion' => 'Dirección de ejemplo',
            'estado' => 'ACTIVO',
        ]);
        $this->assertSame('1000.0000', $user->empleado->sueldo);
        $this->assertSame('2026-01-01', $user->empleado->fecha_contratacion->toDateString());
        $this->assertDatabaseHas('rol', [
            'id_rol' => $user->id_rol,
            'nombre' => 'Administrador',
            'estado' => 'ACTIVO',
        ]);
        $this->assertTrue(Hash::check('initial-test-password', $user->password));
        $this->assertDatabaseCount('users', 0);

        $response = $this->post(route('login.store'), [
            'login' => 'admin@example.invalid',
            'password' => 'initial-test-password',
        ]);

        $response->assertRedirectToRoute('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_repeated_installation_does_not_duplicate_or_reset_the_account(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::query()->firstOrFail();
        $passwordHash = $user->password;
        config(['initial_admin.password' => null]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('usuario', 1);
        $this->assertDatabaseCount('empleado', 1);
        $this->assertDatabaseCount('rol', 1);
        $this->assertSame($passwordHash, $user->fresh()->password);
    }

    public function test_repeated_installation_preserves_changed_passwords_profiles_and_states(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::query()->firstOrFail();
        $user->update(['password' => 'changed-test-password', 'estado' => 'INACTIVO']);
        $user->empleado->update(['direccion' => 'Dirección actualizada', 'sueldo' => '6000.0000', 'estado' => 'INACTIVO']);
        $user->rol->update(['descripcion' => 'Descripción actualizada', 'estado' => 'INACTIVO']);

        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(Hash::check('changed-test-password', $user->fresh()->password));
        $this->assertDatabaseHas('usuario', ['id_usuario' => $user->getKey(), 'estado' => 'INACTIVO']);
        $this->assertDatabaseHas('empleado', [
            'id_empleado' => $user->id_empleado,
            'direccion' => 'Dirección actualizada',
            'estado' => 'INACTIVO',
        ]);
        $this->assertSame('6000.0000', $user->empleado->fresh()->sueldo);
        $this->assertDatabaseHas('rol', [
            'id_rol' => $user->id_rol, 'descripcion' => 'Descripción actualizada', 'estado' => 'INACTIVO',
        ]);
    }

    public function test_installation_reuses_the_existing_employee_and_administrator_role(): void
    {
        $employee = Empleado::factory()->create(['ci' => 'TESTADMIN01', 'nombre' => 'Nombre existente']);
        $role = Rol::factory()->administrator()->create(['descripcion' => 'Rol existente']);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('empleado', 1);
        $this->assertDatabaseCount('rol', 1);
        $this->assertDatabaseHas('usuario', [
            'login' => 'admin@example.invalid',
            'id_empleado' => $employee->getKey(),
            'id_rol' => $role->getKey(),
        ]);
        $this->assertDatabaseHas('empleado', ['ci' => 'TESTADMIN01', 'nombre' => 'Nombre existente']);
        $this->assertDatabaseHas('rol', ['id_rol' => $role->getKey(), 'descripcion' => 'Rol existente']);
    }

    public function test_missing_initial_password_stops_creation_without_partial_records(): void
    {
        config(['initial_admin.password' => null]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Configura INITIAL_ADMIN_PASSWORD');

        try {
            $this->seed(DatabaseSeeder::class);
        } finally {
            $this->assertDatabaseCount('usuario', 0);
            $this->assertDatabaseCount('empleado', 0);
            $this->assertDatabaseCount('rol', 0);
        }
    }
}
