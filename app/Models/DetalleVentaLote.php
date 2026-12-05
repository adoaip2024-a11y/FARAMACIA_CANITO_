<?php

namespace App\Models;

use Database\Factories\DetalleVentaLoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetalleVentaLote extends Model
{
    /** @use HasFactory<DetalleVentaLoteFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'detalle_venta_lote';

    protected $primaryKey = 'id_detalle_venta_lote';

    protected $keyType = 'string';

    /** @return BelongsTo<DetalleVenta, $this> */
    public function detalleVenta(): BelongsTo
    {
        return $this->belongsTo(DetalleVenta::class, 'id_detalle_venta', 'id_detalle_venta');
    }

    /** @return BelongsTo<Lote, $this> */
    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class, 'id_lote', 'id_lote');
    }

    protected function casts(): array
    {
        return ['cantidad' => 'string', 'id_detalle_venta' => 'string', 'id_lote' => 'string'];
    }
}
