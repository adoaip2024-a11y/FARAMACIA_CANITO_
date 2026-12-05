<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarCategoriasRequest;
use App\Http\Requests\EliminarCategoriaRequest;
use App\Http\Requests\GuardarCategoriaRequest;
use App\Models\Categoria;
use App\Services\CategoriaAdministracionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class CategoriaController extends Controller
{
    public function __construct(private readonly CategoriaAdministracionService $categorias) {}

    public function index(BuscarCategoriasRequest $request): View
    {
        return view('catalogo.categorias.index', [
            'categorias' => $this->categorias->listar($request->string('buscar')->toString(), $request->validated('estado'), $request->integer('por_pagina', 25), $request->integer('pagina', 1)),
            'filtros' => $request->validated(),
        ]);
    }

    public function create(): View
    {
        return view('catalogo.categorias.form', ['categoria' => new Categoria(['estado' => Categoria::ACTIVE_STATUS])]);
    }

    public function edit(string $categoria): View
    {
        return view('catalogo.categorias.form', ['categoria' => $this->categorias->detalle($categoria)]);
    }

    public function store(GuardarCategoriaRequest $request): RedirectResponse
    {
        return $this->guardar($request);
    }

    public function update(GuardarCategoriaRequest $request, string $categoria): RedirectResponse
    {
        return $this->guardar($request, $categoria);
    }

    public function destroy(EliminarCategoriaRequest $request, string $categoria): RedirectResponse
    {
        try {
            $this->categorias->eliminar($categoria, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar la categoría.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withErrors(['eliminar' => 'No se pudo eliminar la categoría. Comprueba si tiene productos asociados.']);
        }

        return to_route('catalogo.categorias.admin.index')->with('status', 'Categoría sin productos eliminada correctamente.');
    }

    private function guardar(GuardarCategoriaRequest $request, ?string $id = null): RedirectResponse
    {
        try {
            $this->categorias->guardar($request->validated(), $request->user(), $id);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar la categoría.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar la categoría. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('catalogo.categorias.admin.index')->with('status', 'Categoría guardada correctamente.');
    }
}
