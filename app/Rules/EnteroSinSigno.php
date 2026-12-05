<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class EnteroSinSigno implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', (string) $value) !== 1
            || (strlen((string) $value) === 20 && strcmp((string) $value, '18446744073709551615') > 0)) {
            $fail('El stock mínimo debe ser un entero entre 0 y 18446744073709551615.');
        }
    }
}
