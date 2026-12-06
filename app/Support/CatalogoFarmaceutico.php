<?php

namespace App\Support;

use App\Models\FormaFarmaceutica;
use App\Models\Umedida;

enum CatalogoFarmaceutico: string
{
    case Forma = 'formas-farmaceuticas';
    case Medida = 'unidades-medida';

    public function nombre(): string
    {
        return match ($this) {
            self::Forma => 'forma farmacéutica',
            self::Medida => 'unidad de medida',
        };
    }

    public function titulo(): string
    {
        return match ($this) {
            self::Forma => 'Formas farmacéuticas',
            self::Medida => 'Unidades de medida',
        };
    }

    public function modelo(): FormaFarmaceutica|Umedida
    {
        return match ($this) {
            self::Forma => new FormaFarmaceutica,
            self::Medida => new Umedida,
        };
    }
}
