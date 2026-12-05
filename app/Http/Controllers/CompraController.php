<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarCompraRequest;
use App\Http\Requests\GuardarCompraRequest;
use App\Http\Requests\RecibirCompraRequest;
use App\Services\CompraConsultaService;
use App\Services\CompraRecepcionService;
use App\Services\CompraRegistroService;
use App\Services\InventarioConsultaService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class CompraController extends Controller
{
    public function __construct(
        private readonly CompraConsultaService $consulta,
        private readonly CompraRegistroService $registro,
        private readonly CompraRecepcionService $recepcion,
        private readonly InventarioConsultaService $inventario,
    ) {}

    public function index(BuscarCompraRequest $request): View
    {
        return view('compras.index', ['compras' => $this->consulta->listar($request->validated(), $request->integer('pagina', 1)),
            'proveedores' => $this->consulta->proveedores(), 'filtros' => $request->validated()]);
    }

    public function create(Request $request): View
    {
        $detalles = $request->old('detalles', []);
        $ids = is_array($detalles) ? array_filter(array_column($detalles, 'id_unidad_comercial'), static fn (mixed $v): bool => is_int($v) || (is_string($v) && ctype_digit($v))) : [];

        return view('compras.form', ['proveedores' => $this->consulta->proveedores(), 'seleccionadas' => $this->consulta->seleccionadas(array_values($ids))]);
    }

    public function presentaciones(BuscarCompraRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->consulta->presentaciones($request->string('buscar')->toString())]);
    }

    public function show(string $compra): View
    {
        return view('compras.show', $this->consulta->detalle($compra));
    }

    public function recibir(string $compra): View|RedirectResponse
    {
        $datos = $this->consulta->detalle($compra);
        if ($datos['compra']->estado !== 'BORRADOR') {
            return to_route('compras.show', $compra)->with('status', 'Esta compra ya no admite una nueva recepción.');
        }

        return view('compras.recepcion', $datos + ['posiciones' => $this->inventario->posiciones()]);
    }

    public function store(GuardarCompraRequest $request): RedirectResponse
    {
        try {
            $compra = $this->registro->registrar($request->validated(), $request->user());
        } catch (QueryException $error) {
            return $this->fallo($request, $error);
        }

        return to_route('compras.show', $compra)->with('status', 'Compra guardada como BORRADOR. El inventario se actualizará al confirmar la recepción completa.');
    }

    public function confirmar(RecibirCompraRequest $request, string $compra): RedirectResponse
    {
        try {
            $movimiento = $this->recepcion->recibir($compra, $request->validated(), $request->user());
        } catch (QueryException $error) {
            return $this->fallo($request, $error);
        }

        return to_route('compras.show', $compra)->with('status', 'Recepción completa confirmada. Movimiento de inventario #'.$movimiento->id_movimiento_presentacion.'.');
    }

    private function fallo(Request $request, QueryException $error): RedirectResponse
    {
        Log::error('No se pudo completar la operación de compras.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

        return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'La operación no pudo completarse. No se confirmó ningún cambio parcial. Revisa la compra antes de reintentar.']);
    }
}
