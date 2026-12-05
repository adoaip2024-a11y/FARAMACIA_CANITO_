<?php

namespace Database\Factories;

use App\Models\DetalleVenta;
use App\Models\DetalleVentaLote;
use App\Models\Lote;
use App\Services\ConversionPresentacionService;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;
use LogicException;

/**
 * @extends Factory<DetalleVentaLote>
 */
class DetalleVentaLoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id_lote' => static fn (): never => throw new LogicException('Proporciona un lote existente con origen documental mediante paraAsignacion(). No se fabrican lotes independientes.'),
            'cantidad' => '1', 'id_detalle_venta' => DetalleVenta::factory(),
        ];
    }

    public function paraAsignacion(DetalleVenta $detalle, Lote $lote, int|string $cantidadBase): static
    {
        if ($detalle->getKey() === null || $lote->getKey() === null
            || (string) $detalle->unidadComercial->id_producto !== (string) $lote->id_producto) {
            throw new InvalidArgumentException('La asignación requiere un detalle y lote existentes del mismo producto.');
        }

        return $this->state(fn (): array => ['id_detalle_venta' => $detalle->getKey(), 'id_lote' => $lote->getKey(),
            'cantidad' => app(ConversionPresentacionService::class)->entero($cantidadBase, 'cantidad_base')]);
    }
}
