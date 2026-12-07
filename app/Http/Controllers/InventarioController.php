<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarInventarioRequest;
use App\Http\Requests\MovimientoInventarioRequest;
use App\Http\Requests\RegistrarLoteRequest;
use App\Services\CatalogoAuxiliarService;
use App\Services\InventarioConsultaService;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use App\Services\LoteEstadoService;
use App\Services\LoteRegistroService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;

class InventarioController extends Controller
{
    public function __construct(
        private readonly InventarioConsultaService $inventario,
        private readonly CatalogoAuxiliarService $catalogos,
        private readonly LoteRegistroService $lotes,
        private readonly InventarioMovimientoService $movimientos,
        private readonly InventarioMatrizService $matriz,
        private readonly LoteEstadoService $estados,
    ) {}

    public function index(BuscarInventarioRequest $request): View
    {
        $filtros = $request->filtros();
        $productos = $this->inventario->listar($filtros, $request->integer('por_pagina', 25), $request->integer('pagina', 1));
        $resumenes = [];
        foreach ($productos as $producto) {
            $resumenes[(string) $producto->getKey()] = $this->inventario->resumen($producto);
        }

        return view('inventario.index', array_merge($this->catalogos->filtrosProductos(), compact('productos', 'resumenes', 'filtros')));
    }

    public function producto(string $producto): View
    {
        $registro = $this->inventario->producto($producto);

        return view('inventario.producto', ['producto' => $registro, 'resumen' => $this->inventario->resumen($registro), 'clave' => (string) Str::uuid()]);
    }

    public function lote(string $producto, string $lote): View
    {
        $datos = $this->inventario->lote($producto, $lote);
        $datos['lote']->setRelation('producto', $datos['producto']);

        return view('inventario.lote', $datos + ['claveAjuste' => (string) Str::uuid(), 'claveApertura' => (string) Str::uuid(),
            'impedimentoDesbloqueo' => $datos['lote']->estado === 'BLOQUEADO' ? $this->estados->impedimentoParaDesbloquear($datos['lote']) : null]);
    }

    public function bloquear(Request $request, string $producto, string $lote): RedirectResponse
    {
        $this->estados->bloquear($producto, $lote, $request->user());

        return to_route('inventario.lotes.show', ['producto' => $producto, 'lote' => $lote])
            ->with('status', 'Lote bloqueado. No se usará en ventas ni en salidas FIFO hasta que lo desbloquees. Sus existencias no cambian.');
    }

    public function desbloquear(Request $request, string $producto, string $lote): RedirectResponse
    {
        $this->estados->desbloquear($producto, $lote, $request->user());

        return to_route('inventario.lotes.show', ['producto' => $producto, 'lote' => $lote])
            ->with('status', 'Lote desbloqueado. Vuelve a usarse en ventas y salidas FIFO por orden de vencimiento.');
    }

    public function create(string $producto): View
    {
        return view('inventario.lote-form', ['producto' => $this->inventario->producto($producto),
            'posiciones' => $this->inventario->posiciones(), 'clave' => (string) Str::uuid()]);
    }

    public function store(RegistrarLoteRequest $request, string $producto): RedirectResponse
    {
        return $this->guardar($request, fn (): object => $this->lotes->registrar($producto, $request->validated(), $request->user()));
    }

    public function ajuste(MovimientoInventarioRequest $request, string $producto): RedirectResponse
    {
        return $this->guardar($request, fn (): object => $this->movimientos->ajuste($producto, $request->validated(), $request->user()));
    }

    public function salida(MovimientoInventarioRequest $request, string $producto): RedirectResponse
    {
        return $this->guardar($request, fn (): object => $this->movimientos->salidaFifo($producto, $request->validated(), $request->user()));
    }

    public function apertura(MovimientoInventarioRequest $request, string $producto): RedirectResponse
    {
        return $this->guardar($request, fn (): object => $this->movimientos->apertura($producto, $request->validated(), $request->user()));
    }

    public function matriz(Request $request, string $producto): RedirectResponse
    {
        try {
            $creadas = $this->matriz->inicializar($producto, $request->user());
        } catch (QueryException $error) {
            return $this->fallo($request, $error);
        }

        return to_route('inventario.productos.show', $producto)->with('status', 'Matriz verificada. Registros nuevos en cero: '.$creadas.'. Los saldos anteriores se conservan.');
    }

    public function movimientos(BuscarInventarioRequest $request): View
    {
        return view('inventario.movimientos', ['movimientos' => $this->inventario->movimientos($request->filtros(), $request->integer('pagina', 1)), 'filtros' => $request->filtros()]);
    }

    public function movimiento(string $movimiento): View
    {
        return view('inventario.movimiento', $this->inventario->movimiento($movimiento));
    }

    private function guardar(Request $request, \Closure $operacion): RedirectResponse
    {
        try {
            $movimiento = $operacion();
        } catch (QueryException $error) {
            return $this->fallo($request, $error);
        }

        return to_route('inventario.movimientos.show', $movimiento->id_movimiento_presentacion)
            ->with('status', 'Operación documentada. La clave conserva el mismo resultado ante reintentos.');
    }

    private function fallo(Request $request, QueryException $error): RedirectResponse
    {
        Log::error('No se pudo completar la operación de inventario.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

        return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo completar la operación. Reintenta con la misma clave después de revisar el error.']);
    }
}
