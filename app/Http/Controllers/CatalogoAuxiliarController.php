<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConsultarCatalogosRequest;
use App\Models\Categoria;
use App\Services\CatalogoAuxiliarService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class CatalogoAuxiliarController extends Controller
{
    public function __construct(private readonly CatalogoAuxiliarService $catalogos) {}

    public function categorias(ConsultarCatalogosRequest $request): JsonResponse
    {
        return $this->paginar(
            $this->catalogos->categorias($request->busqueda(), $request->validated('estado', Categoria::ACTIVE_STATUS)),
            $request,
        );
    }

    public function formasFarmaceuticas(ConsultarCatalogosRequest $request): JsonResponse
    {
        return $this->paginar($this->catalogos->formasFarmaceuticas($request->busqueda()), $request);
    }

    public function medidas(ConsultarCatalogosRequest $request): JsonResponse
    {
        return $this->paginar($this->catalogos->medidas($request->busqueda()), $request);
    }

    public function delProducto(string $producto): JsonResponse
    {
        $seleccion = $this->catalogos->catalogosDeProducto($producto);

        return response()->json(['data' => [
            'id_producto' => $seleccion->getKey(),
            'categoria' => $seleccion->categoria,
            'forma_farmaceutica' => $seleccion->formaFarmaceutica,
            'umedida' => $seleccion->medida,
        ]]);
    }

    private function paginar(Builder $query, ConsultarCatalogosRequest $request): JsonResponse
    {
        return response()->json($query->paginate(
            $request->integer('por_pagina', 25),
            ['*'],
            'pagina',
            $request->integer('pagina', 1),
        )->withQueryString());
    }
}
