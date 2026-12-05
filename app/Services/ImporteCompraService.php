<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

class ImporteCompraService
{
    public const MAXIMO = '99999999999999.9999';

    public function __construct(private readonly ConversionPresentacionService $conversiones) {}

    public function importe(mixed $valor, string $campo = 'costo_unitario'): string
    {
        if ((! is_string($valor) && ! is_int($valor)) || preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?\z/', (string) $valor) !== 1) {
            throw ValidationException::withMessages([$campo => 'Introduce un importe no negativo con punto decimal y hasta cuatro decimales.']);
        }

        return (string) BigDecimal::of($valor)->toScale(4);
    }

    public function subtotal(mixed $cantidad, mixed $costo): string
    {
        $resultado = BigDecimal::of($this->importe($costo))->multipliedBy($this->conversiones->entero($cantidad, 'cantidad'));

        return $this->limitar($resultado, 'subtotal');
    }

    /** @param iterable<string> $subtotales */
    public function total(iterable $subtotales): string
    {
        $total = BigDecimal::zero();
        foreach ($subtotales as $subtotal) {
            $total = $total->plus($this->importe($subtotal, 'subtotal'));
        }

        return $this->limitar($total, 'monto_total');
    }

    private function limitar(BigDecimal $importe, string $campo): string
    {
        if ($importe->isGreaterThan(self::MAXIMO)) {
            throw ValidationException::withMessages([$campo => 'El importe supera DECIMAL(18,4). Reduce la cantidad o el costo.']);
        }

        return (string) $importe->toScale(4);
    }
}
