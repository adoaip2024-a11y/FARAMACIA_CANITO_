<?php

namespace App\Services;

use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use App\Support\BusquedaLiteral;
use App\Support\SesionesUsuario;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Administra el personal con las tablas existentes: `empleado` guarda los datos de la persona y
 * `usuario` su cuenta de acceso (una como máximo por empleado), con un rol de `rol`. No se elimina
 * a nadie porque compras, ventas y movimientos guardan qué usuario los registró: se desactiva.
 * Ningún cambio puede dejar al sistema sin un administrador activo, y un administrador no puede
 * quitarse a sí mismo el acceso ni el rol.
 */
class PersonalAdministracionService
{
    private const CAMPOS = ['nombre', 'paterno', 'materno', 'ci', 'telefono', 'direccion', 'sueldo', 'fecha_contratacion'];

    /** @return LengthAwarePaginator<int, Empleado> */
    public function listar(string $buscar = '', ?string $estado = null, int $porPagina = 25, int $pagina = 1): LengthAwarePaginator
    {
        $query = Empleado::query()->with('usuario.rol')->orderBy('nombre')->orderBy('paterno')->orderBy('materno')->orderBy('id_empleado');
        if (trim($buscar) !== '') {
            $patron = BusquedaLiteral::patron(trim($buscar));
            $query->where(static function (Builder $nested) use ($patron): void {
                $nested->whereRaw("nombre LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("paterno LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("materno LIKE ? ESCAPE '!'", [$patron])->orWhereRaw("ci LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereHas('usuario', static fn (Builder $usuario) => $usuario->whereRaw("login LIKE ? ESCAPE '!'", [$patron]));
            });
        }
        if ($estado !== null && $estado !== '') {
            $query->where('estado', $estado);
        }

        return $query->paginate($porPagina, ['*'], 'pagina', $pagina)->withQueryString();
    }

    public function detalle(int|string $id): Empleado
    {
        return Empleado::query()->with('usuario.rol')->findOrFail($id);
    }

    /** @return Collection<int, Rol> roles que se pueden asignar a una cuenta */
    public function rolesActivos(): Collection
    {
        return Rol::query()->where('estado', Rol::ACTIVE_STATUS)->orderBy('nombre')->orderBy('id_rol')->get();
    }

    public function crearCargo(string $nombre, User $actor): Rol
    {
        $this->autorizar($actor);
        $nombre = Str::squish($nombre);
        if ($nombre === '' || mb_strlen($nombre) > 255) {
            throw ValidationException::withMessages(['nombre_cargo' => 'Escribe un nombre de cargo de hasta 255 caracteres.']);
        }

        return (new Rol)->getConnection()->transaction(function () use ($actor, $nombre): Rol {
            $this->bloquearCuentas($actor);
            // El rol Administrador ya existe y serializa las altas, incluso cuando las hacen dos cuentas distintas.
            Rol::query()->where('nombre', Rol::ADMINISTRATOR)->orderBy('id_rol')->lockForUpdate()->firstOrFail();
            $existente = Rol::query()->whereRaw('LOWER(TRIM(nombre)) = LOWER(?)', [$nombre])->lockForUpdate()->first();
            if ($existente !== null) {
                throw ValidationException::withMessages(['nombre_cargo' => $existente->estado === Rol::ACTIVE_STATUS
                    ? 'Este cargo ya existe. Elígelo en la lista.' : 'Ya existe un cargo inactivo con este nombre.']);
            }

            return Rol::query()->create(['nombre' => $nombre, 'estado' => Rol::ACTIVE_STATUS]);
        });
    }

    /**
     * Estado de acceso de un empleado: si su cuenta está habilitada o por qué no lo está.
     *
     * @return array{habilitada: bool, texto: string}
     */
    public function acceso(Empleado $empleado): array
    {
        $usuario = $empleado->usuario;

        return match (true) {
            $usuario === null => ['habilitada' => false, 'texto' => 'Sin cuenta'],
            $empleado->estado !== Empleado::ACTIVE_STATUS => ['habilitada' => false, 'texto' => 'Empleado inactivo'],
            $usuario->estado !== User::ACTIVE_STATUS => ['habilitada' => false, 'texto' => 'Cuenta desactivada'],
            $usuario->rol?->estado !== Rol::ACTIVE_STATUS => ['habilitada' => false, 'texto' => 'Rol inactivo'],
            default => ['habilitada' => true, 'texto' => 'Cuenta habilitada'],
        };
    }

    /**
     * Registra o actualiza los datos de un empleado. Al registrarlo queda ACTIVO.
     *
     * @param  array{nombre: string, paterno?: string|null, materno?: string|null, ci: string, telefono?: string|null, direccion?: string|null, sueldo: string, fecha_contratacion: string, estado?: string}  $datos
     */
    public function guardarEmpleado(array $datos, User $actor, int|string|null $id = null): Empleado
    {
        $this->autorizar($actor);
        $usuarioDelEmpleado = $id === null ? null : User::query()->where('id_empleado', $id)->value('id_usuario');

        try {
            $empleado = (new Empleado)->getConnection()->transaction(function () use ($datos, $actor, $id, $usuarioDelEmpleado): Empleado {
                $this->bloquearCuentas($actor, $usuarioDelEmpleado);
                $empleado = $id === null ? new Empleado(['estado' => Empleado::ACTIVE_STATUS]) : Empleado::query()->lockForUpdate()->findOrFail($id);
                $estadoAnterior = $empleado->estado;
                foreach (self::CAMPOS as $campo) {
                    $valor = isset($datos[$campo]) ? trim((string) $datos[$campo]) : null;
                    $empleado->{$campo} = $valor === '' ? null : $valor;
                }
                $empleado->sueldo = (string) BigDecimal::of($empleado->sueldo)->toScale(4);
                if ($empleado->exists && isset($datos['estado'])) {
                    $empleado->estado = $datos['estado'];
                }
                if ($empleado->estado !== Empleado::ACTIVE_STATUS && (string) $empleado->getKey() === (string) $actor->id_empleado) {
                    throw ValidationException::withMessages(['estado' => 'No puedes desactivar tu propio registro de empleado: perderías el acceso al sistema.']);
                }
                $repetido = Empleado::query()->whereRaw('LOWER(TRIM(ci)) = LOWER(?)', [$empleado->ci]);
                if ($empleado->exists) {
                    $repetido->whereKeyNot($empleado->getKey());
                }
                if ($repetido->exists()) {
                    throw ValidationException::withMessages(['ci' => 'Ya existe un empleado con este CI.']);
                }
                if (! $empleado->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo guardar el empleado.']);
                }
                if ($estadoAnterior === Empleado::ACTIVE_STATUS && $empleado->estado !== Empleado::ACTIVE_STATUS) {
                    $this->asegurarAdministradorActivo();
                }

                return $empleado;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['ci' => 'Ya existe un empleado con este CI.']);
        }

        if ($usuarioDelEmpleado !== null && $empleado->wasChanged('estado') && $empleado->estado !== Empleado::ACTIVE_STATUS) {
            SesionesUsuario::cerrar($usuarioDelEmpleado);
        }

        return $empleado;
    }

    /** @param array{login: string, id_rol: int|string, password: string} $datos */
    public function crearCuenta(int|string $empleado, array $datos, User $actor): User
    {
        $this->autorizar($actor);
        $login = User::normalizeLogin($datos['login']);

        try {
            $usuario = (new User)->getConnection()->transaction(function () use ($empleado, $datos, $actor, $login): User {
                $this->bloquearCuentas($actor);
                $registro = Empleado::query()->lockForUpdate()->findOrFail($empleado);
                if ($registro->usuario()->exists()) {
                    throw ValidationException::withMessages(['login' => 'Este empleado ya tiene una cuenta de usuario.']);
                }
                if ($registro->estado !== Empleado::ACTIVE_STATUS) {
                    throw ValidationException::withMessages(['login' => 'Activa al empleado antes de crearle una cuenta.']);
                }
                $rol = $this->rolAsignable($datos['id_rol']);
                if (User::query()->whereRaw('LOWER(login) = ?', [$login])->exists()) {
                    throw ValidationException::withMessages(['login' => 'Este nombre de usuario ya está en uso. Elige otro.']);
                }

                return User::query()->forceCreate(['login' => $login, 'password' => Hash::make($datos['password']), 'estado' => User::ACTIVE_STATUS,
                    'fecha_creacion' => now(), 'id_empleado' => $registro->getKey(), 'id_rol' => $rol->getKey()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['login' => 'Este nombre de usuario ya está en uso o el empleado ya recibió una cuenta. Revisa la ficha del empleado.']);
        }
        $this->registrar('Cuenta de usuario creada.', $usuario, $actor, ['id_rol' => (string) $usuario->id_rol]);

        return $usuario;
    }

    public function cambiarRol(int|string $empleado, int|string $rol, User $actor): User
    {
        $usuario = $this->modificarCuenta($empleado, $actor, 'No puedes cambiar tu propio rol. Pide a otro administrador que lo haga.',
            function (User $usuario) use ($rol): void {
                $usuario->id_rol = $this->rolAsignable($rol)->getKey();
            });
        $this->registrar('Rol de usuario cambiado.', $usuario, $actor, ['id_rol' => (string) $usuario->id_rol]);

        return $usuario;
    }

    public function cambiarEstadoCuenta(int|string $empleado, string $estado, User $actor): User
    {
        $usuario = $this->modificarCuenta($empleado, $actor, 'No puedes desactivar tu propia cuenta.', static function (User $usuario) use ($estado): void {
            if ($usuario->estado === $estado) {
                throw ValidationException::withMessages(['estado' => $estado === User::ACTIVE_STATUS ? 'La cuenta ya está activa.' : 'La cuenta ya está desactivada.']);
            }
            $usuario->estado = $estado;
        });
        if ($usuario->estado !== User::ACTIVE_STATUS) {
            SesionesUsuario::cerrar($usuario->getKey());
        }
        $this->registrar('Estado de cuenta cambiado.', $usuario, $actor, ['estado' => $usuario->estado]);

        return $usuario;
    }

    public function restablecerContrasena(int|string $empleado, string $password, User $actor): User
    {
        $usuario = $this->modificarCuenta($empleado, $actor, 'Para cambiar tu propia contraseña usa «Cambiar mi contraseña»: ahí se pide la contraseña actual.',
            static function (User $usuario) use ($password): void {
                $usuario->password = Hash::make($password);
            });
        SesionesUsuario::cerrar($usuario->getKey());
        $this->registrar('Contraseña restablecida por un administrador.', $usuario, $actor);

        return $usuario;
    }

    /**
     * Aplica un cambio a la cuenta de otro empleado dentro de una transacción con las cuentas bloqueadas,
     * y comprueba al final que sigue habiendo un administrador activo.
     *
     * @param  callable(User): void  $cambio
     */
    private function modificarCuenta(int|string $empleado, User $actor, string $siEsPropia, callable $cambio): User
    {
        $this->autorizar($actor);
        $id = User::query()->where('id_empleado', $empleado)->value('id_usuario');
        if ($id === null) {
            Empleado::query()->findOrFail($empleado);
            throw ValidationException::withMessages(['cuenta' => 'Este empleado todavía no tiene una cuenta de usuario.']);
        }
        if ((string) $id === (string) $actor->getKey()) {
            throw ValidationException::withMessages(['cuenta' => $siEsPropia]);
        }

        return (new User)->getConnection()->transaction(function () use ($id, $empleado, $actor, $cambio): User {
            $this->bloquearCuentas($actor, $id);
            $usuario = User::query()->where('id_empleado', $empleado)->whereKey($id)->firstOrFail();
            $cambio($usuario);
            if (! $usuario->save()) {
                throw ValidationException::withMessages(['cuenta' => 'No se pudo guardar la cuenta.']);
            }
            $this->asegurarAdministradorActivo();

            return $usuario->load(['empleado', 'rol']);
        });
    }

    /**
     * Bloquea, en orden de id, la cuenta del administrador que actúa y la cuenta afectada, y vuelve a
     * comprobar que quien actúa sigue siendo un administrador activo. Así dos administradores no pueden
     * quitarse el acceso uno al otro al mismo tiempo.
     */
    private function bloquearCuentas(User $actor, int|string|null $otra = null): void
    {
        $ids = array_values(array_unique(array_filter([(int) $actor->getKey(), $otra === null ? null : (int) $otra])));
        sort($ids);
        User::query()->whereKey($ids)->orderBy('id_usuario')->lockForUpdate()->get(['id_usuario']);
        $vigente = User::query()->with(['empleado', 'rol'])->find($actor->getKey());
        if ($vigente === null || ! $vigente->isActive() || ! $vigente->isAdministrator()) {
            throw new AuthorizationException;
        }
    }

    private function asegurarAdministradorActivo(): void
    {
        $hay = User::query()->with(['empleado', 'rol'])->where('estado', User::ACTIVE_STATUS)->get()
            ->contains(static fn (User $usuario): bool => $usuario->isActive() && $usuario->isAdministrator());
        if (! $hay) {
            throw ValidationException::withMessages(['cuenta' => 'El sistema debe conservar al menos un administrador activo.']);
        }
    }

    private function rolAsignable(int|string $id): Rol
    {
        $rol = Rol::query()->whereKey($id)->where('estado', Rol::ACTIVE_STATUS)->first();
        if ($rol === null) {
            throw ValidationException::withMessages(['id_rol' => 'Elige un rol activo de la lista.']);
        }

        return $rol;
    }

    private function autorizar(User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string, string> $extra */
    private function registrar(string $mensaje, User $usuario, User $actor, array $extra = []): void
    {
        Log::info($mensaje, ['id_usuario' => (string) $usuario->getKey(), 'id_empleado' => (string) $usuario->id_empleado,
            'id_actor' => (string) $actor->getKey()] + $extra);
    }
}
