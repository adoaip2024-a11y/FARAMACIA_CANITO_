<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['login', 'password', 'estado', 'fecha_creacion', 'id_empleado', 'id_rol'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ACTIVE_STATUS = 'ACTIVO';

    public $timestamps = false;

    protected $table = 'usuario';

    protected $primaryKey = 'id_usuario';

    protected $rememberTokenName = '';

    /** Canonical PHP policy: UTF-8 lowercase and trim ASCII outer whitespace; not SQL TRIM. */
    public static function normalizeLogin(string $login): string
    {
        return Str::lower(trim($login));
    }

    /** @return Attribute<string, string> */
    protected function login(): Attribute
    {
        return Attribute::make(
            set: static fn (string $value): string => self::normalizeLogin($value),
        );
    }

    /**
     * @param  iterable<object|array{id_usuario: int|string, login: string}>  $records
     * @return array{collisions: list<list<int|string>>, noncanonical_ids: list<int|string>}
     */
    public static function auditLogins(iterable $records): array
    {
        $groups = [];
        $noncanonical = [];
        foreach ($records as $record) {
            $record = (array) $record;
            $login = $record['login'];
            $canonical = self::normalizeLogin($login);
            $groups['login:'.$canonical][] = $record['id_usuario'];
            if ($canonical !== $login) {
                $noncanonical[] = $record['id_usuario'];
            }
        }

        return [
            'collisions' => array_values(array_filter($groups, static fn (array $ids): bool => count($ids) > 1)),
            'noncanonical_ids' => $noncanonical,
        ];
    }

    /** @return BelongsTo<Empleado, $this> */
    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class, 'id_empleado', 'id_empleado');
    }

    /** @return BelongsTo<Rol, $this> */
    public function rol(): BelongsTo
    {
        return $this->belongsTo(Rol::class, 'id_rol', 'id_rol');
    }

    public function isActive(): bool
    {
        return $this->estado === self::ACTIVE_STATUS
            && $this->empleado?->estado === Empleado::ACTIVE_STATUS
            && $this->rol?->estado === Rol::ACTIVE_STATUS;
    }

    public function isAdministrator(): bool
    {
        return $this->rol?->nombre === Rol::ADMINISTRATOR;
    }

    public function puedeOperarVentas(): bool
    {
        return $this->isActive() && ($this->isAdministrator() || Str::lower(trim($this->rol->nombre)) === 'vendedor');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_creacion' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
