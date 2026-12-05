<?php

namespace App\Models;

use Database\Factories\ProductoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['nombre', 'concentracion', 'contenido', 'descripcion', 'estado', 'stock_minimo', 'requiere_vencimiento', 'id_categoria', 'id_forma_farmaceutica', 'id_medida'])]
class Producto extends Model
{
    /** @use HasFactory<ProductoFactory> */
    use HasFactory;

    public const ACTIVE_STATUS = 'ACTIVO';

    public const INACTIVE_STATUS = 'INACTIVO';

    public $timestamps = false;

    protected $table = 'producto';

    protected $primaryKey = 'id_producto';

    /** @return BelongsTo<Categoria, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class, 'id_categoria', 'id_categoria');
    }

    /** @return BelongsTo<FormaFarmaceutica, $this> */
    public function formaFarmaceutica(): BelongsTo
    {
        return $this->belongsTo(FormaFarmaceutica::class, 'id_forma_farmaceutica', 'id_forma_farmaceutica');
    }

    /** @return BelongsTo<Umedida, $this> */
    public function medida(): BelongsTo
    {
        return $this->belongsTo(Umedida::class, 'id_medida', 'id_medida');
    }

    /** @return HasMany<UnidadComercial, $this> */
    public function unidadesComerciales(): HasMany
    {
        return $this->hasMany(UnidadComercial::class, 'id_producto', 'id_producto');
    }

    /** @return HasOne<UnidadComercial, $this> */
    public function unidadBase(): HasOne
    {
        return $this->hasOne(UnidadComercial::class, 'id_producto', 'id_producto')
            ->where('es_unidad_base', true);
    }

    /** @return HasMany<Lote, $this> */
    public function lotes(): HasMany
    {
        return $this->hasMany(Lote::class, 'id_producto', 'id_producto');
    }

    /** @return HasMany<ExistenciaPresentacion, $this> */
    public function existenciasPresentacion(): HasMany
    {
        return $this->hasMany(ExistenciaPresentacion::class, 'id_producto', 'id_producto');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'stock_minimo' => 'decimal:0',
            'requiere_vencimiento' => 'boolean',
        ];
    }
}
