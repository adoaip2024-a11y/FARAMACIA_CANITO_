<?php

namespace App\Models;

use Database\Factories\EmpleadoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['nombre', 'paterno', 'materno', 'sueldo', 'telefono', 'fecha_contratacion', 'ci', 'direccion', 'estado'])]
class Empleado extends Model
{
    /** @use HasFactory<EmpleadoFactory> */
    use HasFactory;

    public const ACTIVE_STATUS = 'ACTIVO';

    public $timestamps = false;

    protected $table = 'empleado';

    protected $primaryKey = 'id_empleado';

    /** @return HasOne<User, $this> */
    public function usuario(): HasOne
    {
        return $this->hasOne(User::class, 'id_empleado', 'id_empleado');
    }

    public function fullName(): string
    {
        return implode(' ', array_filter(array_map(static fn (?string $parte): string => trim((string) $parte), [$this->nombre, $this->paterno, $this->materno]),
            static fn (string $parte): bool => $parte !== ''));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sueldo' => 'decimal:4',
            'fecha_contratacion' => 'date',
        ];
    }
}
