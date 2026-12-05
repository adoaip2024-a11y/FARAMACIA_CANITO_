<?php

namespace Database\Seeders;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class InitialAdministratorSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $email = User::normalizeLogin((string) config('initial_admin.email'));

            if (User::query()->where('login', $email)->exists()) {
                return;
            }

            $password = config('initial_admin.password');

            if (! is_string($password) || $password === '') {
                throw new RuntimeException('Configura INITIAL_ADMIN_PASSWORD en .env antes de crear el administrador inicial.');
            }

            $role = Rol::query()->firstOrCreate(
                ['nombre' => Rol::ADMINISTRATOR],
                [
                    'descripcion' => 'Administración del sistema de FARMACIA CANITO.',
                    'estado' => Rol::ACTIVE_STATUS,
                ],
            );

            $employee = Empleado::query()->firstOrCreate(
                ['ci' => 'TESTADMIN01'],
                [
                    'nombre' => 'Administrador',
                    'paterno' => 'Ejemplo',
                    'materno' => 'Pruebas',
                    'telefono' => '00000000',
                    'direccion' => 'Dirección de ejemplo',
                    'sueldo' => '1000.0000',
                    'fecha_contratacion' => '2026-01-01',
                    'estado' => Empleado::ACTIVE_STATUS,
                ],
            );

            User::query()->create([
                'login' => $email,
                'password' => Hash::make($password),
                'estado' => User::ACTIVE_STATUS,
                'fecha_creacion' => now(),
                'id_empleado' => $employee->getKey(),
                'id_rol' => $role->getKey(),
            ]);
        });
    }
}
