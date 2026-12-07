<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Cambio de la contraseña propia. Pide la contraseña actual y limita los intentos fallidos.
 * Solo actualiza `usuario.password`; el controlador renueva la sesión y cierra las demás.
 */
class ContrasenaPropiaService
{
    public const INTENTOS = 5;

    public function cambiar(User $usuario, string $actual, string $nueva): void
    {
        $clave = 'cambiar-contrasena:'.$usuario->getKey();
        if (RateLimiter::tooManyAttempts($clave, self::INTENTOS)) {
            throw ValidationException::withMessages(['password_actual' => 'Demasiados intentos con una contraseña actual incorrecta. Inténtalo de nuevo en '
                .RateLimiter::availableIn($clave).' segundos.']);
        }

        $guardada = (string) User::query()->whereKey($usuario->getKey())->value('password');
        if (! Hash::check($actual, $guardada)) {
            RateLimiter::hit($clave, 300);
            throw ValidationException::withMessages(['password_actual' => 'La contraseña actual no es correcta.']);
        }
        if (Hash::check($nueva, $guardada)) {
            throw ValidationException::withMessages(['password' => 'La nueva contraseña debe ser distinta de la actual.']);
        }

        $usuario->getConnection()->transaction(function () use ($usuario, $nueva, $guardada): void {
            if (User::query()->whereKey($usuario->getKey())->lockForUpdate()->value('password') !== $guardada) {
                throw ValidationException::withMessages(['password_actual' => 'Tu contraseña cambió mientras se procesaba. Vuelve a intentarlo.']);
            }
            $usuario->forceFill(['password' => Hash::make($nueva)])->save();
        });

        RateLimiter::clear($clave);
        Log::info('Contraseña propia cambiada.', ['id_usuario' => (string) $usuario->getKey()]);
    }
}
