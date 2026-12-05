<?php

namespace Database\Factories;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UnidadComercial>
 */
class UnidadComercialFactory extends Factory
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
            'sigla' => 'TAB',
            'descripcion' => null,
            'estado' => UnidadComercial::ACTIVE_STATUS,
            'factor_conversion_base' => '1',
            'es_unidad_base' => true,
            'precio_venta' => '1.0000',
            'habilitada_compra' => false,
            'habilitada_venta' => true,
            'cod_barra' => null,
            'id_producto' => Producto::factory(),
            'id_unidad_fraccionamiento' => null,
        ];
    }
}
