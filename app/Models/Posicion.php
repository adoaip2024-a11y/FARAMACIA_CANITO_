<?php

namespace App\Models;

use Database\Factories\PosicionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['codigo', 'descripcion'])]
class Posicion extends Model
{
    /** @use HasFactory<PosicionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'posicion';

    protected $primaryKey = 'id_posicion';

    /** Texto con el que se identifica una posición en los formularios de lotes y recepciones. */
    public static function etiqueta(string $estante, string $fila, string $posicion): string
    {
        return 'Estante '.$estante.' · Fila '.$fila.' · Posición '.$posicion;
    }

    /** @return BelongsTo<Fila, $this> */
    public function fila(): BelongsTo
    {
        return $this->belongsTo(Fila::class, 'id_fila', 'id_fila');
    }

    /** @return HasMany<Lote, $this> */
    public function lotes(): HasMany
    {
        return $this->hasMany(Lote::class, 'id_posicion', 'id_posicion');
    }
}
