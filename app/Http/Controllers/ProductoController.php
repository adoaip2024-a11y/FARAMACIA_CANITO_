<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarProductosRequest;
use App\Http\Requests\GuardarProductoRequest;
use App\Services\CatalogoAuxiliarService;
use App\Services\InventarioConsultaService;
use App\Services\ProductoAdministracionService;
use App\Services\ProductoConsultaService;
use App\Services\ProductoHistorialService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class ProductoController extends Controller
{
    public function __construct(
        private readonly ProductoConsultaService $productos,
        private readonly CatalogoAuxiliarService $catalogos,
        private readonly ProductoAdministracionService $administracion,
        private readonly ProductoHistorialService $historial,
    ) {}

    public function index(BuscarProductosRequest $request): View
    {
        $filtros = $request->filtros();
        $porPagina = $request->integer('por_pagina', 25);

        return view('catalogo.productos.index', array_merge($this->catalogos->filtrosProductos(), [
            'productos' => $this->productos->listar($filtros, $porPagina, $request->integer('pagina', 1)),
            'filtros' => $filtros,
            'porPagina' => $porPagina,
        ]));
    }

    public function show(string $producto, InventarioConsultaService $inventario): View
    {
        $registro = $this->productos->detalle($producto)->loadMissing('lotes.existenciasPresentacion');
        $resumen = $inventario->resumen($registro);

        return view('catalogo.productos.show', [
            'producto' => $registro,
            'existencias' => $resumen['presentaciones'],
            'totalFisico' => $resumen['fisico'],
        ]);
    }

    public function create(): View
    {
        return view('catalogo.productos.form', array_merge($this->catalogos->formularioProductos(), [
            'producto' => null, 'conHistorial' => false,
        ]));
    }

    public function store(GuardarProductoRequest $request): RedirectResponse
    {
        $datos = $request->validated();
        try {
            $producto = $this->administracion->registrar($datos);
        } catch (QueryException $exception) {
            return $this->errorPersistencia($request, $exception);
        }

        $mensaje = isset($datos['empaque']['tipo'])
            ? 'Producto y empaque registrados. Si hay un blíster, actívalo primero. Después edita la Caja para habilitar su compra.'
            : 'Producto y unidad base registrados correctamente.';

        return to_route('catalogo.productos.show', $producto)->with('status', $mensaje);
    }

    public function edit(string $producto): View
    {
        $registro = $this->productos->detalle($producto);

        return view('catalogo.productos.form', array_merge($this->catalogos->formularioProductos($registro), [
            'producto' => $registro, 'conHistorial' => $this->historial->tieneHistorial($registro),
        ]));
    }

    public function update(GuardarProductoRequest $request, string $producto): RedirectResponse
    {
        try {
            $registro = $this->administracion->actualizar($producto, $request->validated());
        } catch (QueryException $exception) {
            return $this->errorPersistencia($request, $exception);
        }

        return to_route('catalogo.productos.show', $registro)->with('status', 'Producto actualizado correctamente.');
    }

    private function errorPersistencia(GuardarProductoRequest $request, QueryException $exception): RedirectResponse
    {
        Log::error('No se pudo completar el guardado del catálogo.', ['tipo' => $exception::class, 'codigo' => (string) $exception->getCode()]);
        $response = $request->isMethod('POST')
            ? to_route('catalogo.productos.create')
            : to_route('catalogo.productos.edit', ['producto' => $request->route('producto')]);

        return $response->withInput($request->except(['_token', '_method']))
            ->withErrors(['guardar' => 'No se pudo completar el guardado. Conservamos el formulario para su revisión.']);
    }
}
