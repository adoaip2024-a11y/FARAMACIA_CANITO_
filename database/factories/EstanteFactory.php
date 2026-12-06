<?php

namespace Database\Factories;

use App\Models\Estante;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Estante>
 */
class EstanteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'codigo' => 'E-'.fake()->unique()->numerify('####'),
            'descripcion' => null,
            'ubicacion' => 'Sala de ventas',
        ];
    }
}
