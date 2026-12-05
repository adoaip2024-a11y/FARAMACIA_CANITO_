<?php

namespace App\Models;

use Database\Factories\CompraFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['fecha', 'nro_documento', 'id_proveedor'])]
class Compra extends Model
{
    /** @use HasFactory<CompraFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'compra';

    protected $primaryKey = 'id_compra';

    protected $keyType = 'string';

    /** @return BelongsTo<Proveedor, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'id_proveedor', 'id_proveedor');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario', 'id_usuario');
    }

    /** @return HasMany<DetalleCompra, $this> */
    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleCompra::class, 'id_compra', 'id_compra');
    }

    protected function casts(): array
    {
        return ['id_usuario' => 'string', 'id_proveedor' => 'string', 'fecha' => 'immutable_date', 'monto_total' => 'decimal:4'];
    }
}
