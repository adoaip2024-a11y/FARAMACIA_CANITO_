<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarPersonalRequest;
use App\Http\Requests\CambiarCuentaEmpleadoRequest;
use App\Http\Requests\CrearCargoRequest;
use App\Http\Requests\CrearCuentaEmpleadoRequest;
use App\Http\Requests\GuardarEmpleadoRequest;
use App\Http\Requests\RestablecerContrasenaRequest;
use App\Models\Empleado;
use App\Services\PersonalAdministracionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class PersonalController extends Controller
{
    public function __construct(private readonly PersonalAdministracionService $personal) {}

    public function index(BuscarPersonalRequest $request): View
    {
        $empleados = $this->personal->listar($request->string('buscar')->toString(), $request->validated('estado'),
            $request->integer('por_pagina', 25), $request->integer('pagina', 1));

        return view('personal.index', ['empleados' => $empleados, 'filtros' => $request->validated(), 'personal' => $this->personal, 'roles' => $this->personal->rolesActivos()]);
    }

    public function create(): View
    {
        return view('personal.form', ['empleado' => new Empleado(['estado' => Empleado::ACTIVE_STATUS])]);
    }

    public function show(Request $request, string $empleado): View
    {
        $registro = $this->personal->detalle($empleado);

        return view('personal.show', ['empleado' => $registro, 'acceso' => $this->personal->acceso($registro),
            'roles' => $this->personal->rolesActivos(), 'esPropio' => (string) $registro->getKey() === (string) $request->user()->id_empleado]);
    }

    public function edit(Request $request, string $empleado): View
    {
        $registro = $this->personal->detalle($empleado);

        return view('personal.form', ['empleado' => $registro, 'esPropio' => (string) $registro->getKey() === (string) $request->user()->id_empleado]);
    }

    public function store(GuardarEmpleadoRequest $request): RedirectResponse
    {
        return $this->guardar($request);
    }

    public function update(GuardarEmpleadoRequest $request, string $empleado): RedirectResponse
    {
        return $this->guardar($request, $empleado);
    }

    public function registrarCargo(CrearCargoRequest $request): RedirectResponse
    {
        try {
            $cargo = $this->personal->crearCargo($request->validated('nombre_cargo'), $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo registrar el cargo.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->only('nombre_cargo', 'empleado'))->withErrors(['nombre_cargo' => 'No se pudo guardar el cargo. Revisa la lista antes de volver a intentarlo.']);
        }

        $empleado = $request->validated('empleado');
        $respuesta = $empleado === null ? to_route('personal.index') : to_route('personal.show', $empleado);

        return $respuesta->with('cargo_registrado', (string) $cargo->getKey())
            ->with('status', 'Cargo registrado: '.$cargo->nombre.'. Ya puedes asignarlo a una cuenta.');
    }

    public function crearCuenta(CrearCuentaEmpleadoRequest $request, string $empleado): RedirectResponse
    {
        return $this->cuenta($request, $empleado, fn () => $this->personal->crearCuenta($empleado, $request->validated(), $request->user()),
            'Cuenta creada. Entrega el usuario y la contraseña al empleado en persona; podrá cambiar la contraseña desde su cuenta.');
    }

    public function cambiarCuenta(CambiarCuentaEmpleadoRequest $request, string $empleado): RedirectResponse
    {
        if ($request->filled('id_rol')) {
            return $this->cuenta($request, $empleado, fn () => $this->personal->cambiarRol($empleado, $request->integer('id_rol'), $request->user()),
                'Rol actualizado. Se aplica desde la siguiente página que abra el empleado.');
        }
        $estado = $request->string('estado')->toString();

        return $this->cuenta($request, $empleado, fn () => $this->personal->cambiarEstadoCuenta($empleado, $estado, $request->user()),
            $estado === 'ACTIVO' ? 'Cuenta activada.' : 'Cuenta desactivada. No podrá ingresar hasta que la actives; si tenía la sesión abierta, se cierra en su siguiente acción.');
    }

    public function restablecerContrasena(RestablecerContrasenaRequest $request, string $empleado): RedirectResponse
    {
        return $this->cuenta($request, $empleado, fn () => $this->personal->restablecerContrasena($empleado, $request->string('password')->toString(), $request->user()),
            'Contraseña restablecida. Entrégala al empleado en persona; podrá cambiarla desde su cuenta.');
    }

    private function guardar(GuardarEmpleadoRequest $request, ?string $id = null): RedirectResponse
    {
        try {
            $empleado = $this->personal->guardarEmpleado($request->validated(), $request->user(), $id);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar el empleado.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar el empleado. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('personal.show', $empleado)->with('status', $id === null
            ? 'Empleado registrado. Si va a usar el sistema, créale una cuenta de usuario abajo.' : 'Datos del empleado actualizados.');
    }

    /** @param callable(): mixed $accion */
    private function cuenta(Request $request, string $empleado, callable $accion, string $exito): RedirectResponse
    {
        try {
            $accion();
        } catch (PDOException $error) {
            Log::error('No se pudo guardar la cuenta del empleado.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return to_route('personal.show', $empleado)->withInput($request->except(['_token', '_method', 'password', 'password_confirmation']))
                ->withErrors(['cuenta' => 'No se pudo guardar la cuenta. Revisa la ficha del empleado antes de volver a intentarlo.']);
        }

        return to_route('personal.show', $empleado)->with('status', $exito);
    }
}
