<?php

namespace App\Http\Controllers;

use App\Http\Requests\CambiarContrasenaRequest;
use App\Services\ContrasenaPropiaService;
use App\Support\SesionesUsuario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Cuenta propia de quien inició sesión: por ahora, el cambio de su contraseña. */
class CuentaController extends Controller
{
    public function editarContrasena(Request $request): View
    {
        return view('cuenta.contrasena', ['user' => $request->user()]);
    }

    public function actualizarContrasena(CambiarContrasenaRequest $request, ContrasenaPropiaService $contrasenas): RedirectResponse
    {
        $contrasenas->cambiar($request->user(), $request->string('password_actual')->toString(), $request->string('password')->toString());
        $request->session()->regenerate(true);
        SesionesUsuario::cerrar($request->user()->getKey(), $request->session()->getId());

        return to_route('cuenta.contrasena.edit')->with('status', 'Contraseña actualizada. Úsala la próxima vez que inicies sesión.'
            .(config('session.driver') === 'database' ? ' Si tenías la sesión abierta en otro equipo, se cerró.' : ''));
    }
}
