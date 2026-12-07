<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/**
 * Presenta importes en bolivianos. La base guarda DECIMAL(18,4), pero en pantalla se muestran dos decimales,
 * como 12.50. Solo se agregan más decimales cuando el importe guardado los tiene distintos de cero (0.125),
 * para no ocultar ni redondear ningún valor.
 */
class Importe
{
    public static function mostrar(string|int|null $valor): string
    {
        if ($valor === null || $valor === '') {
            return '';
        }
        $importe = BigDecimal::of((string) $valor)->strippedOfTrailingZeros();

        return (string) ($importe->getScale() < 2 ? $importe->toScale(2) : $importe);
    }
}
