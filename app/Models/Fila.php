<?php

namespace App\Models;

use Database\Factories\FilaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['codigo', 'descripcion'])]
class Fila extends Model
{
    /** @use HasFactory<FilaFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'fila';

    protected $primaryKey = 'id_fila';

    /** @return BelongsTo<Estante, $this> */
    public function estante(): BelongsTo
    {
        return $this->belongsTo(Estante::class, 'id_estante', 'id_estante');
    }

    /** @return HasMany<Posicion, $this> */
    public function posiciones(): HasMany
    {
        return $this->hasMany(Posicion::class, 'id_fila', 'id_fila');
    }
}
