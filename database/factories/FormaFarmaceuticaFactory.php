<?php

namespace Database\Factories;

use App\Models\FormaFarmaceutica;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FormaFarmaceutica>
 */
class FormaFarmaceuticaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => 'Tableta',
            'descripcion' => null,
        ];
    }
}
