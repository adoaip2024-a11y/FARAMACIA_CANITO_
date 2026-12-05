<?php

namespace Database\Factories;

use App\Models\Categoria;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Umedida;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Producto>
 */
class ProductoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => 'Producto de prueba '.fake()->unique()->numerify('######'),
            'concentracion' => '500 mg',
            'contenido' => '1 tableta',
            'descripcion' => null,
            'estado' => Producto::ACTIVE_STATUS,
            'stock_minimo' => '0',
            'requiere_vencimiento' => true,
            'id_categoria' => Categoria::factory(),
            'id_forma_farmaceutica' => FormaFarmaceutica::factory(),
            'id_medida' => Umedida::factory(),
        ];
    }
}
