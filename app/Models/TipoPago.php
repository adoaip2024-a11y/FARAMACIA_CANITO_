<?php

namespace App\Models;

use Database\Factories\TipoPagoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['nombre', 'estado'])]
class TipoPago extends Model
{
    /** @use HasFactory<TipoPagoFactory> */
    use HasFactory;

    public const ACTIVE_STATUS = 'ACTIVO';

    public const INACTIVE_STATUS = 'INACTIVO';

    public $timestamps = false;

    protected $table = 'tipo_pago';

    protected $primaryKey = 'id_tipo_pago';

    protected $keyType = 'string';

    /** @return HasMany<DetallePago, $this> */
    public function pagos(): HasMany
    {
        return $this->hasMany(DetallePago::class, 'id_tipo_pago', 'id_tipo_pago');
    }
}
