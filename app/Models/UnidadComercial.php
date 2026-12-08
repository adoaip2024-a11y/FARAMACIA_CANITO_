<?php

namespace App\Models;

use App\Support\BusquedaLiteral;
use Database\Factories\UnidadComercialFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

#[Fillable(['nombre', 'sigla', 'descripcion', 'estado', 'factor_conversion_base', 'es_unidad_base', 'precio_venta', 'habilitada_compra', 'habilitada_venta', 'cod_barra', 'id_unidad_fraccionamiento'])]
class UnidadComercial extends Model
{
    /** @use HasFactory<UnidadComercialFactory> */
    use HasFactory;

    public const ACTIVE_STATUS = 'ACTIVO';

    public const INACTIVE_STATUS = 'INACTIVO';

    public $timestamps = false;

    protected $table = 'unidad_comercial';

    protected $primaryKey = 'id_unidad_comercial';

    protected static function booted(): void
    {
        static::saving(static function (self $unidad): void {
            if (! $unidad->isDirty(['id_unidad_comercial', 'id_producto', 'id_unidad_fraccionamiento'])
                || $unidad->id_unidad_fraccionamiento === null) {
                return;
            }

            if ($unidad->getKey() !== null
                && (string) $unidad->getKey() === (string) $unidad->id_unidad_fraccionamiento) {
                throw new DomainException('Una presentación no puede fraccionarse en sí misma.');
            }

            if ($unidad->getConnection()->transactionLevel() === 0) {
                throw new LogicException('El fraccionamiento debe guardarse dentro de una transacción con bloqueo del producto.');
            }

            if ($unidad->producto()->lockForUpdate()->first() === null) {
                throw new DomainException('La presentación debe pertenecer a un producto existente.');
            }

            $unidades = $unidad->newQuery()
                ->where('id_producto', $unidad->id_producto)
                ->lockForUpdate()
                ->get(['id_unidad_comercial', 'id_producto', 'id_unidad_fraccionamiento']);

            $unidad->assertFraccionamientoSinCiclos($unidades);
        });
    }

    /**
     * Validate a product's locked presentation snapshot using this model's proposed destination.
     *
     * @param  iterable<UnidadComercial>  $unidades
     */
    public function assertFraccionamientoSinCiclos(iterable $unidades): void
    {
        $porId = [];
        foreach ($unidades as $unidad) {
            if ($unidad->getKey() !== null
                && (string) $unidad->id_producto === (string) $this->id_producto) {
                $porId[(string) $unidad->getKey()] = $unidad;
            }
        }

        $visitadas = [];
        if ($this->getKey() !== null) {
            $visitadas[(string) $this->getKey()] = true;
        }

        $destino = $this->id_unidad_fraccionamiento;
        while ($destino !== null) {
            $id = (string) $destino;
            if (isset($visitadas[$id])) {
                throw new DomainException('La cadena de fraccionamiento contiene un ciclo.');
            }

            $visitadas[$id] = true;
            if (! isset($porId[$id])) {
                throw new DomainException('El destino de fraccionamiento debe existir y pertenecer al mismo producto.');
            }

            $destino = $porId[$id]->id_unidad_fraccionamiento;
        }
    }

    /** @return BelongsTo<Producto, $this> */
    /** @param Builder<UnidadComercial> $query */
    public function scopeCoincideConBusqueda(Builder $query, string $buscar): void
    {
        $buscar = trim($buscar);
        if ($buscar === '') {
            return;
        }

        $palabras = preg_split('/\s+/u', $buscar, -1, PREG_SPLIT_NO_EMPTY) ?: [$buscar];
        $query->where(static function (Builder $presentacion) use ($buscar, $palabras): void {
            $presentacion->where('cod_barra', $buscar)->orWhere(static function (Builder $texto) use ($palabras): void {
                foreach ($palabras as $palabra) {
                    $patron = BusquedaLiteral::patron($palabra);
                    $texto->where(static fn (Builder $opcion): Builder => $opcion
                        ->whereRaw("unidad_comercial.nombre LIKE ? ESCAPE '!'", [$patron])
                        ->orWhereHas('producto', static fn (Builder $producto): Builder => $producto
                            ->whereRaw("producto.nombre LIKE ? ESCAPE '!'", [$patron])
                            ->orWhereRaw("producto.concentracion LIKE ? ESCAPE '!'", [$patron])));
                }
            });
        });
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'id_producto', 'id_producto');
    }

    /** @return BelongsTo<UnidadComercial, $this> */
    public function unidadFraccionamiento(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_unidad_fraccionamiento', 'id_unidad_comercial');
    }

    /** @return HasMany<UnidadComercial, $this> */
    public function presentacionesContenedoras(): HasMany
    {
        return $this->hasMany(self::class, 'id_unidad_fraccionamiento', 'id_unidad_comercial');
    }

    /** @return HasMany<ExistenciaPresentacion, $this> */
    public function existenciasPresentacion(): HasMany
    {
        return $this->hasMany(ExistenciaPresentacion::class, 'id_unidad_comercial', 'id_unidad_comercial');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'factor_conversion_base' => 'decimal:0',
            'es_unidad_base' => 'boolean',
            'precio_venta' => 'decimal:4',
            'habilitada_compra' => 'boolean',
            'habilitada_venta' => 'boolean',
        ];
    }
}
