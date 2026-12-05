<?php

namespace Database\Factories;

use App\Models\Compra;
use App\Models\Proveedor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Compra>
 */
class CompraFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fecha' => '2026-11-28', 'estado' => 'BORRADOR', 'monto_total' => '0.0000',
            'nro_documento' => 'F7-FIXTURE-'.fake()->unique()->uuid(),
            'id_usuario' => 1, 'id_proveedor' => Proveedor::factory(),
        ];
    }
}
