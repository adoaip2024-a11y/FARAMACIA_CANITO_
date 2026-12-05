<?php

namespace Database\Factories;

use App\Models\DetalleVenta;
use App\Models\UnidadComercial;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DetalleVenta>
 */
class DetalleVentaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cantidad' => '1', 'precio_unitario' => '1.0000', 'subtotal' => '1.0000',
            'id_venta' => Venta::factory(), 'id_unidad_comercial' => UnidadComercial::factory(),
        ];
    }
}
