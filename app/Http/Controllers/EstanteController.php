<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarUbicacionesRequest;
use App\Http\Requests\EliminarUbicacionRequest;
use App\Http\Requests\GuardarEstanteRequest;
use App\Models\Estante;
use App\Services\UbicacionAdministracionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class EstanteController extends Controller
{
    public function __construct(private readonly UbicacionAdministracionService $ubicaciones) {}

    public function index(BuscarUbicacionesRequest $request): View
    {
        return view('inventario.ubicaciones.index', [
            'estantes' => $this->ubicaciones->listarEstantes($request->string('buscar')->toString(), $request->integer('por_pagina', 25), $request->integer('pagina', 1)),
            'filtros' => $request->validated(),
        ]);
    }

    public function create(): View
    {
        return view('inventario.ubicaciones.form', ['nivel' => 'estante', 'registro' => new Estante, 'estante' => null, 'fila' => null]);
    }

    public function show(string $estante): View
    {
        return view('inventario.ubicaciones.estante', ['estante' => $this->ubicaciones->estante($estante)]);
    }

    public function edit(string $estante): View
    {
        $registro = $this->ubicaciones->estante($estante);

        return view('inventario.ubicaciones.form', ['nivel' => 'estante', 'registro' => $registro, 'estante' => $registro, 'fila' => null]);
    }

    public function store(GuardarEstanteRequest $request): RedirectResponse
    {
        return $this->guardar($request);
    }

    public function update(GuardarEstanteRequest $request, string $estante): RedirectResponse
    {
        return $this->guardar($request, $estante);
    }

    public function destroy(EliminarUbicacionRequest $request, string $estante): RedirectResponse
    {
        try {
            $this->ubicaciones->eliminarEstante($estante, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar el estante.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withErrors(['eliminar' => 'No se pudo eliminar el estante. Comprueba si tiene filas registradas.']);
        }

        return to_route('inventario.ubicaciones.index')->with('status', 'Estante eliminado correctamente.');
    }

    private function guardar(GuardarEstanteRequest $request, ?string $id = null): RedirectResponse
    {
        try {
            $estante = $this->ubicaciones->guardarEstante($request->validated(), $request->user(), $id);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar el estante.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar el estante. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('inventario.ubicaciones.estantes.show', $estante)
            ->with('status', $id === null ? 'Estante registrado. Ahora puedes agregar sus filas.' : 'Estante actualizado correctamente.');
    }
}
