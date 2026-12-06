<?php

namespace App\Models;

use Database\Factories\EstanteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable(['codigo', 'descripcion', 'ubicacion'])]
class Estante extends Model
{
    /** @use HasFactory<EstanteFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'estante';

    protected $primaryKey = 'id_estante';

    /** @return HasMany<Fila, $this> */
    public function filas(): HasMany
    {
        return $this->hasMany(Fila::class, 'id_estante', 'id_estante');
    }

    /** @return HasManyThrough<Posicion, Fila, $this> */
    public function posiciones(): HasManyThrough
    {
        return $this->hasManyThrough(Posicion::class, Fila::class, 'id_estante', 'id_fila', 'id_estante', 'id_fila');
    }
}
