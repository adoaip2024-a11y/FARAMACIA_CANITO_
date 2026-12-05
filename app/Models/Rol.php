<?php

namespace App\Models;

use Database\Factories\RolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['nombre', 'descripcion', 'estado'])]
class Rol extends Model
{
    /** @use HasFactory<RolFactory> */
    use HasFactory;

    public const ACTIVE_STATUS = 'ACTIVO';

    public const ADMINISTRATOR = 'Administrador';

    public $timestamps = false;

    protected $table = 'rol';

    protected $primaryKey = 'id_rol';

    /** @return HasMany<User, $this> */
    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class, 'id_rol', 'id_rol');
    }
}
