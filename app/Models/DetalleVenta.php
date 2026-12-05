<?php

namespace App\Models;

use Database\Factories\DetalleVentaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DetalleVenta extends Model
{
    /** @use HasFactory<DetalleVentaFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'detalle_venta';

    protected $primaryKey = 'id_detalle_venta';

    protected $keyType = 'string';

    /** @return BelongsTo<Venta, $this> */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'id_venta', 'id_venta');
    }

    /** @return BelongsTo<UnidadComercial, $this> */
    public function unidadComercial(): BelongsTo
    {
        return $this->belongsTo(UnidadComercial::class, 'id_unidad_comercial', 'id_unidad_comercial');
    }

    /** @return HasMany<DetalleVentaLote, $this> */
    public function asignacionesLote(): HasMany
    {
        return $this->hasMany(DetalleVentaLote::class, 'id_detalle_venta', 'id_detalle_venta');
    }

    protected function casts(): array
    {
        return ['id_venta' => 'string', 'id_unidad_comercial' => 'string', 'cantidad' => 'string', 'precio_unitario' => 'decimal:4', 'subtotal' => 'decimal:4'];
    }
}
