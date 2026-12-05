<?php

namespace Database\Factories;

use App\Models\TipoPago;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TipoPago>
 */
class TipoPagoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => 'EFECTIVO', 'estado' => 'ACTIVO',
        ];
    }
}
