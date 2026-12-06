<?php

namespace Database\Factories;

use App\Models\Fila;
use App\Models\Posicion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Posicion>
 */
class PosicionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'codigo' => 'P-'.fake()->unique()->numerify('####'),
            'descripcion' => null,
            'id_fila' => Fila::factory(),
        ];
    }
}
