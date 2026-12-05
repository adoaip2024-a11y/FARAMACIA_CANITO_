<?php

namespace App\Support;

class BusquedaLiteral
{
    public static function patron(string $texto): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $texto).'%';
    }
}
