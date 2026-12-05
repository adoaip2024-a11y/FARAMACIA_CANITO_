<?php

namespace App\Models;

use Database\Factories\DetalleCompraFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DetalleCompra extends Model
{
    /** @use HasFactory<DetalleCompraFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'detalle_compra';

    protected $primaryKey = 'id_detalle_compra';

    protected $keyType = 'string';

    /** @return BelongsTo<Compra, $this> */
    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class, 'id_compra', 'id_compra');
    }

    /** @return BelongsTo<UnidadComercial, $this> */
    public function unidadComercial(): BelongsTo
    {
        return $this->belongsTo(UnidadComercial::class, 'id_unidad_comercial', 'id_unidad_comercial');
    }

    /** @return HasMany<Lote, $this> */
    public function lotes(): HasMany
    {
        return $this->hasMany(Lote::class, 'id_detalle_compra', 'id_detalle_compra');
    }

    protected function casts(): array
    {
        return ['id_compra' => 'string', 'id_unidad_comercial' => 'string', 'cantidad' => 'string', 'costo_unitario' => 'decimal:4', 'subtotal' => 'decimal:4'];
    }
}
