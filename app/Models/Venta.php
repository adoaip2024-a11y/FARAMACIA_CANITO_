<?php

namespace App\Models;

use Database\Factories\VentaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Venta extends Model
{
    /** @use HasFactory<VentaFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'venta';

    protected $primaryKey = 'id_venta';

    protected $keyType = 'string';

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente', 'id_cliente');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario', 'id_usuario');
    }

    /** @return HasMany<DetalleVenta, $this> */
    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleVenta::class, 'id_venta', 'id_venta');
    }

    /** @return HasMany<DetallePago, $this> */
    public function pagos(): HasMany
    {
        return $this->hasMany(DetallePago::class, 'id_venta', 'id_venta');
    }

    protected function casts(): array
    {
        return ['id_usuario' => 'string', 'id_cliente' => 'string', 'fecha' => 'immutable_date', 'monto_total' => 'decimal:4'];
    }
}
