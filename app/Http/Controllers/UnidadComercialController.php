<?php

namespace App\Http\Controllers;

use App\Http\Requests\GuardarUnidadComercialRequest;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionAprobacionService;
use App\Services\PoliticaPresentacionService;
use App\Services\ProductoConsultaService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class UnidadComercialController extends Controller
{
    public function __construct(
        private readonly ProductoConsultaService $productos,
        private readonly UnidadComercialAdministracionService $administracion,
        private readonly UnidadComercialHistorialService $historial,
        private readonly PoliticaPresentacionService $politica,
    ) {}

    public function create(string $producto): View
    {
        return $this->formulario($producto);
    }

    public function edit(string $producto, string $unidad): View
    {
        return $this->formulario($producto, $unidad);
    }

    public function store(GuardarUnidadComercialRequest $request, string $producto): RedirectResponse
    {
        try {
            $this->administracion->registrar($producto, $request->validated());
        } catch (QueryException $exception) {
            return $this->errorPersistencia($request, $exception);
        }

        return to_route('catalogo.productos.show', $producto)
            ->with('status', 'Presentación registrada INACTIVO, con compra y venta deshabilitadas. Matriz inicializada en cero sin alterar saldos.');
    }

    public function update(GuardarUnidadComercialRequest $request, string $producto, string $unidad): RedirectResponse
    {
        try {
            $this->administracion->actualizar($producto, $unidad, $request->validated());
        } catch (QueryException $exception) {
            return $this->errorPersistencia($request, $exception);
        }

        return to_route('catalogo.productos.show', $producto)->with('status', 'Presentación actualizada conservando el historial y las cantidades de inventario.');
    }

    private function formulario(string $idProducto, ?string $idUnidad = null): View
    {
        $producto = $this->productos->detalle($idProducto);
        $unidad = $idUnidad === null ? null : $producto->unidadesComerciales->first(
            static fn (UnidadComercial $registro): bool => (string) $registro->getKey() === $idUnidad,
        );
        abort_if($idUnidad !== null && $unidad === null, 404);
        $bases = $producto->unidadesComerciales->where('es_unidad_base', true);
        abort_if($bases->count() !== 1, 409, 'El producto requiere exactamente una unidad base antes de administrar sus presentaciones.');
        $envase = null;
        foreach ($producto->unidadesComerciales as $registro) {
            $envase ??= $this->politica->clasificacion($producto, $registro, $bases->first())['tipo_envase_primario'] ?? null;
        }

        return view('catalogo.unidades.form', [
            'producto' => $producto,
            'unidad' => $unidad,
            'base' => $bases->first(),
            'estructuraProtegida' => $unidad !== null && ($unidad->es_unidad_base || $this->historial->estructuraProtegida($unidad, $producto->unidadesComerciales)),
            'politica' => $unidad === null ? null : $this->politica->clasificacion($producto, $unidad, $bases->first()),
            'envase' => $envase,
            'envases' => PoliticaPresentacionAprobacionService::NOMBRES_ENVASE,
        ]);
    }

    private function errorPersistencia(GuardarUnidadComercialRequest $request, QueryException $exception): RedirectResponse
    {
        Log::error('No se pudo guardar la presentación comercial.', ['tipo' => $exception::class, 'codigo' => (string) $exception->getCode()]);
        $route = $request->isMethod('POST') ? 'catalogo.unidades.create' : 'catalogo.unidades.edit';

        return to_route($route, array_filter(['producto' => $request->route('producto'), 'unidad' => $request->route('unidad')]))
            ->withInput($request->except(['_token', '_method']))
            ->withErrors(['guardar' => 'No se pudo completar el guardado. Conservamos el formulario para su revisión.']);
    }
}
