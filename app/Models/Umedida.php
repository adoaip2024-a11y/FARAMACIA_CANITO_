<?php

namespace App\Models;

use Database\Factories\UmedidaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['nombre', 'sigla'])]
class Umedida extends Model
{
    /** @use HasFactory<UmedidaFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'umedida';

    protected $primaryKey = 'id_medida';

    /** @return HasMany<Producto, $this> */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class, 'id_medida', 'id_medida');
    }
}
