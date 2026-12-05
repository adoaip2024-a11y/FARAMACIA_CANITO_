<?php

namespace App\Models;

use Database\Factories\DetallePagoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetallePago extends Model
{
    /** @use HasFactory<DetallePagoFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'detalle_pago';

    protected $primaryKey = 'id_detalle_pago';

    protected $keyType = 'string';

    /** @return BelongsTo<Venta, $this> */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'id_venta', 'id_venta');
    }

    /** @return BelongsTo<TipoPago, $this> */
    public function tipoPago(): BelongsTo
    {
        return $this->belongsTo(TipoPago::class, 'id_tipo_pago', 'id_tipo_pago');
    }

    protected function casts(): array
    {
        return ['monto' => 'decimal:4', 'fecha_pago' => 'immutable_datetime', 'id_venta' => 'string', 'id_tipo_pago' => 'string'];
    }
}
