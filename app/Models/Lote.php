<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lote extends Model
{
    public $timestamps = false;

    protected $table = 'lote';

    protected $primaryKey = 'id_lote';

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'id_producto', 'id_producto');
    }

    /** @return HasMany<ExistenciaPresentacion, $this> */
    public function existenciasPresentacion(): HasMany
    {
        return $this->hasMany(ExistenciaPresentacion::class, 'id_lote', 'id_lote');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fecha_fabricacion' => 'date',
            'fecha_vencimiento' => 'date',
            'cantidad_inicial' => 'decimal:0',
            'cantidad_disponible' => 'decimal:0',
        ];
    }
}
