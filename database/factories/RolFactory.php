<?php

namespace Database\Factories;

use App\Models\Rol;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rol>
 */
class RolFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => 'Vendedor',
            'descripcion' => 'Atención y ventas de la farmacia.',
            'estado' => Rol::ACTIVE_STATUS,
        ];
    }

    public function administrator(): static
    {
        return $this->state(fn (array $attributes): array => [
            'nombre' => Rol::ADMINISTRATOR,
            'descripcion' => 'Administración del sistema de FARMACIA CANITO.',
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['estado' => 'INACTIVO']);
    }
}
