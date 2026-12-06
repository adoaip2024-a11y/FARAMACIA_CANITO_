<?php

namespace App\Models;

use App\Services\ClienteVentaService;
use Database\Factories\ClienteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['nombre', 'apellido', 'ci', 'telefono', 'direccion'])]
class Cliente extends Model
{
    /** @use HasFactory<ClienteFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'cliente';

    protected $primaryKey = 'id_cliente';

    protected $keyType = 'string';

    /** El nombre «Cliente no registrado» identifica el registro que Ventas usa para las ventas sin cliente. */
    public function esReservado(): bool
    {
        return Str::lower(trim((string) $this->nombre)) === Str::lower(ClienteVentaService::NO_REGISTRADO);
    }

    /** @return HasMany<Venta, $this> */
    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class, 'id_cliente', 'id_cliente');
    }
}
