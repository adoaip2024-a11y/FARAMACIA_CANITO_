<?php

namespace Database\Factories;

use App\Models\Empleado;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Empleado>
 */
class EmpleadoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => fake()->firstName(),
            'paterno' => fake()->lastName(),
            'materno' => fake()->lastName(),
            'sueldo' => '3500.0000',
            'telefono' => fake()->numerify('7#######'),
            'fecha_contratacion' => '2026-01-01',
            'ci' => fake()->unique()->numerify('#######'),
            'direccion' => fake()->streetAddress(),
            'estado' => Empleado::ACTIVE_STATUS,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['estado' => 'INACTIVO']);
    }
}
