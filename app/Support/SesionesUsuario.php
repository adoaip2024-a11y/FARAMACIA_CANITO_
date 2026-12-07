<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Cierra las sesiones abiertas de una cuenta cuando cambia su contraseña o se desactiva.
 * Solo es posible con el driver `database` (el de `.env.example`), que guarda `user_id`
 * en la tabla de sesiones de Laravel. Con otros drivers no hay forma de enumerarlas y
 * la cuenta desactivada se cierra igualmente en su siguiente acción.
 */
class SesionesUsuario
{
    public static function cerrar(int|string $usuario, ?string $exceptoSesion = null): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
            ->where('user_id', $usuario)
            ->when($exceptoSesion !== null, static fn ($query) => $query->where('id', '!=', $exceptoSesion))
            ->delete();
    }
}
