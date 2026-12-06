<?php

namespace Database\Factories;

use App\Models\Estante;
use App\Models\Fila;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Fila>
 */
class FilaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'codigo' => 'F-'.fake()->unique()->numerify('####'),
            'descripcion' => null,
            'id_estante' => Estante::factory(),
        ];
    }
}
