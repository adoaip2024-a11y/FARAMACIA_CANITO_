<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConsultarCatalogosRequest;
use App\Http\Requests\GuardarCatalogoFarmaceuticoRequest;
use App\Services\CatalogoFarmaceuticoAdministracionService;
use App\Support\CatalogoFarmaceutico;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class CatalogoFarmaceuticoController extends Controller
{
    public function __construct(private readonly CatalogoFarmaceuticoAdministracionService $catalogos) {}

    public function index(ConsultarCatalogosRequest $request, CatalogoFarmaceutico $catalogo): View
    {
        return view('catalogo.auxiliares.index', [
            'catalogo' => $catalogo,
            'registros' => $this->catalogos->listar($catalogo, $request->busqueda(), $request->integer('por_pagina', 25), $request->integer('pagina', 1)),
            'filtros' => $request->validated(),
        ]);
    }

    public function create(CatalogoFarmaceutico $catalogo): View
    {
        return view('catalogo.auxiliares.form', ['catalogo' => $catalogo, 'registro' => null]);
    }

    public function edit(CatalogoFarmaceutico $catalogo, string $registro): View
    {
        return view('catalogo.auxiliares.form', ['catalogo' => $catalogo, 'registro' => $this->catalogos->detalle($catalogo, $registro)]);
    }

    public function store(GuardarCatalogoFarmaceuticoRequest $request, CatalogoFarmaceutico $catalogo): RedirectResponse
    {
        return $this->guardar($request, $catalogo);
    }

    public function update(GuardarCatalogoFarmaceuticoRequest $request, CatalogoFarmaceutico $catalogo, string $registro): RedirectResponse
    {
        return $this->guardar($request, $catalogo, $registro);
    }

    private function guardar(GuardarCatalogoFarmaceuticoRequest $request, CatalogoFarmaceutico $catalogo, ?string $registro = null): RedirectResponse
    {
        $parametros = ['catalogo' => $catalogo->value];
        try {
            $this->catalogos->guardar($catalogo, $request->validated(), $request->user(), $registro);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar el catálogo farmacéutico.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return ($registro === null
                ? to_route('catalogo.auxiliares.admin.create', $parametros)
                : to_route('catalogo.auxiliares.admin.edit', $parametros + ['registro' => $registro]))
                ->withInput($request->validated())
                ->withErrors(['guardar' => 'No se pudo guardar el registro. Revisa el listado antes de reintentar.']);
        }

        return to_route('catalogo.auxiliares.admin.index', $parametros)
            ->with('status', $registro === null ? 'Registro creado correctamente.' : 'Cambios guardados correctamente.');
    }
}
