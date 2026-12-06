<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarClientesRequest;
use App\Http\Requests\EliminarClienteRequest;
use App\Http\Requests\GuardarClienteRequest;
use App\Models\Cliente;
use App\Services\ClienteAdministracionService;
use App\Services\ClienteVentaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class ClienteController extends Controller
{
    public function __construct(private readonly ClienteAdministracionService $clientes) {}

    public function index(BuscarClientesRequest $request): View
    {
        return view('ventas.clientes.index', [
            'clientes' => $this->clientes->listar($request->string('buscar')->toString(), $request->integer('por_pagina', 25), $request->integer('pagina', 1)),
            'filtros' => $request->validated(),
        ]);
    }

    public function create(): View
    {
        return view('ventas.clientes.form', ['cliente' => new Cliente]);
    }

    public function show(string $cliente): View
    {
        $registro = $this->clientes->detalle($cliente);

        return view('ventas.clientes.show', ['cliente' => $registro, 'ventas' => $this->clientes->ultimasVentas($registro)]);
    }

    public function edit(string $cliente): View|RedirectResponse
    {
        $registro = $this->clientes->detalle($cliente);
        if ($registro->esReservado()) {
            return to_route('ventas.clientes.admin.show', $registro)
                ->withErrors(['guardar' => 'El registro reservado «'.ClienteVentaService::NO_REGISTRADO.'» lo administra Ventas y no se modifica.']);
        }

        return view('ventas.clientes.form', ['cliente' => $registro]);
    }

    public function store(GuardarClienteRequest $request): RedirectResponse
    {
        return $this->guardar($request);
    }

    public function update(GuardarClienteRequest $request, string $cliente): RedirectResponse
    {
        return $this->guardar($request, $cliente);
    }

    public function destroy(EliminarClienteRequest $request, string $cliente): RedirectResponse
    {
        try {
            $this->clientes->eliminar($cliente, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar el cliente.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withErrors(['eliminar' => 'No se pudo eliminar el cliente. Comprueba si tiene ventas registradas.']);
        }

        return to_route('ventas.clientes.admin.index')->with('status', 'Cliente eliminado correctamente.');
    }

    private function guardar(GuardarClienteRequest $request, ?string $id = null): RedirectResponse
    {
        try {
            $cliente = $this->clientes->guardar($request->validated(), $request->user(), $id);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar el cliente.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar el cliente. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('ventas.clientes.admin.show', $cliente)
            ->with('status', $id === null ? 'Cliente registrado correctamente.' : 'Cliente actualizado correctamente.')
            ->with('cliente_guardado', ['id' => (string) $cliente->getKey(), 'nombre' => trim($cliente->nombre.' '.$cliente->apellido),
                'ci' => $cliente->ci, 'nuevo' => $id === null]);
    }
}
