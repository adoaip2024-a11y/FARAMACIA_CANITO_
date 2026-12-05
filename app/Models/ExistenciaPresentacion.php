<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExistenciaPresentacion extends Model
{
    public $timestamps = false;

    protected $table = 'existencia_presentacion';

    protected $primaryKey = 'id_existencia_presentacion';

    /** @return BelongsTo<Lote, $this> */
    public function lote(): BelongsTo
    {
        return $this->belongsTo(Lote::class, 'id_lote', 'id_lote');
    }

    /** @return BelongsTo<UnidadComercial, $this> */
    public function unidadComercial(): BelongsTo
    {
        return $this->belongsTo(UnidadComercial::class, 'id_unidad_comercial', 'id_unidad_comercial');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cantidad' => 'decimal:0'];
    }
}
