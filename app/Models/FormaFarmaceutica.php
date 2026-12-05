<?php

namespace App\Models;

use Database\Factories\FormaFarmaceuticaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['nombre', 'descripcion'])]
class FormaFarmaceutica extends Model
{
    /** @use HasFactory<FormaFarmaceuticaFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'forma_farmaceutica';

    protected $primaryKey = 'id_forma_farmaceutica';

    /** @return HasMany<Producto, $this> */
    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class, 'id_forma_farmaceutica', 'id_forma_farmaceutica');
    }
}
