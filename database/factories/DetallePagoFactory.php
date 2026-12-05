<?php

namespace Database\Factories;

use App\Models\DetallePago;
use App\Models\TipoPago;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DetallePago>
 */
class DetallePagoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monto' => '1.0000', 'fecha_pago' => '2026-11-28 12:00:00', 'referencia_pago' => null,
            'id_tipo_pago' => TipoPago::factory(), 'id_venta' => Venta::factory(),
        ];
    }
}
