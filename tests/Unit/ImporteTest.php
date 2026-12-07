<?php

namespace Tests\Unit;

use App\Support\Importe;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ImporteTest extends TestCase
{
    #[TestWith(['12.5000', '12.50'])]
    #[TestWith(['15', '15.00'])]
    #[TestWith(['0.0000', '0.00'])]
    #[TestWith(['1000.0000', '1000.00'])]
    #[TestWith(['7.7500', '7.75'])]
    #[TestWith(['0.1250', '0.125'])]
    #[TestWith(['0.3333', '0.3333'])]
    #[TestWith(['99999999999999.9999', '99999999999999.9999'])]
    public function test_amounts_show_two_decimals_without_hiding_stored_digits(string $guardado, string $texto): void
    {
        $this->assertSame($texto, Importe::mostrar($guardado));
    }

    public function test_integers_and_missing_amounts(): void
    {
        $this->assertSame('3.00', Importe::mostrar(3));
        $this->assertSame('', Importe::mostrar(null));
        $this->assertSame('', Importe::mostrar(''));
    }
}
