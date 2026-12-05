<?php

namespace Database\Factories;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\UnidadComercial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DetalleCompra>
 */
class DetalleCompraFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cantidad' => '2', 'costo_unitario' => '10.1234', 'subtotal' => '20.2468',
            'id_compra' => Compra::factory(), 'id_unidad_comercial' => UnidadComercial::factory(),
        ];
    }
}
