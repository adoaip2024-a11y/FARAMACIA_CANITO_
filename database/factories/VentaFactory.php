<?php

namespace Database\Factories;

use App\Models\Cliente;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Venta>
 */
class VentaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fecha' => '2026-11-28', 'hora' => '12:00:00', 'monto_total' => '1.0000', 'nro_comprobante' => 'F8-'.fake()->unique()->uuid(),
            'estado' => 'BORRADOR', 'id_usuario' => 1, 'id_cliente' => Cliente::factory(),
        ];
    }
}
