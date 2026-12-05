<?php

namespace Tests\Unit;

use App\Rules\EnteroSinSigno;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnteroSinSignoTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> */
    public static function cantidades(): iterable
    {
        yield 'cero entero' => [0, true];
        yield 'cero texto' => ['0', true];
        yield 'positivo' => [12, true];
        yield 'limite PHP' => [PHP_INT_MAX, true];
        yield 'mayor que PHP' => ['9223372036854775808', true];
        yield 'maximo unsigned' => ['18446744073709551615', true];
        yield 'excede unsigned' => ['18446744073709551616', false];
        yield 'demasiados digitos' => ['100000000000000000000', false];
        yield 'negativo' => [-1, false];
        yield 'fraccion' => ['1.5', false];
        yield 'float' => [1.0, false];
        yield 'notacion exponencial' => ['1e3', false];
        yield 'ceros innecesarios' => ['001', false];
        yield 'espacios' => [' 1 ', false];
        yield 'signo' => ['+1', false];
        yield 'booleano' => [true, false];
        yield 'array' => [[1], false];
        yield 'nulo' => [null, false];
        yield 'vacio' => ['', false];
    }

    #[DataProvider('cantidades')]
    public function test_unsigned_integer_range_is_validated_without_float_conversion(mixed $value, bool $valid): void
    {
        $messages = [];
        (new EnteroSinSigno)->validate('stock_minimo', $value, static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        $this->assertSame($valid ? [] : ['El stock mínimo debe ser un entero entre 0 y 18446744073709551615.'], $messages);
    }
}
