<?php

namespace Database\Factories;

use App\Models\Umedida;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Umedida>
 */
class UmedidaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => 'Miligramo',
            'sigla' => 'mg',
        ];
    }
}
