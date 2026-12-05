<?php

namespace Database\Factories;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'login' => User::normalizeLogin(fake()->unique()->userName()),
            'password' => static::$password ??= Hash::make('password'),
            'estado' => User::ACTIVE_STATUS,
            'fecha_creacion' => now(),
            'id_empleado' => Empleado::factory(),
            'id_rol' => Rol::factory()->administrator(),
        ];
    }

    /**
     * Indicate that the account is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'estado' => 'INACTIVO',
        ]);
    }
}
