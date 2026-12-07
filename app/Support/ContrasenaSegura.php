<?php

namespace App\Support;

use Closure;

/**
 * Reglas comunes para una contraseña nueva: al menos 8 caracteres, una letra y un número,
 * repetida en `{campo}_confirmation`. Bcrypt solo usa los primeros 72 bytes, así que se
 * rechaza lo que supere ese tamaño en lugar de recortarlo sin avisar.
 */
class ContrasenaSegura
{
    public const MINIMO = 8;

    public const MAXIMO_BYTES = 72;

    /** @return array<string, array<int, mixed>> */
    public static function reglas(string $campo = 'password'): array
    {
        return [
            $campo => ['bail', 'required', 'string', 'min:'.self::MINIMO, static function (string $attribute, mixed $value, Closure $fail): void {
                if (strlen((string) $value) > self::MAXIMO_BYTES) {
                    $fail('La contraseña admite como máximo 72 caracteres (la ñ y las letras con tilde cuentan doble).');
                } elseif (preg_match('/\p{L}/u', (string) $value) !== 1 || preg_match('/\p{N}/u', (string) $value) !== 1) {
                    $fail('La contraseña debe tener al menos una letra y un número.');
                }
            }, 'confirmed'],
            $campo.'_confirmation' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public static function mensajes(string $campo = 'password'): array
    {
        return [
            $campo.'.required' => 'Escribe la nueva contraseña.',
            $campo.'.string' => 'Escribe una contraseña válida.',
            $campo.'.min' => 'La contraseña debe tener al menos 8 caracteres.',
            $campo.'.confirmed' => 'Las dos contraseñas nuevas no coinciden.',
            $campo.'_confirmation.required' => 'Repite la nueva contraseña para confirmarla.',
            $campo.'_confirmation.string' => 'Repite la nueva contraseña para confirmarla.',
        ];
    }
}
