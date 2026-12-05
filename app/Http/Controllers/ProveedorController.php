<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarCompraRequest;
use App\Http\Requests\GuardarProveedorRequest;
use App\Models\Proveedor;
use App\Services\ProveedorService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class ProveedorController extends Controller
{
    public function __construct(private readonly ProveedorService $proveedores) {}

    public function index(BuscarCompraRequest $request): View
    {
        return view('compras.proveedores.index', ['proveedores' => $this->proveedores->listar($request->string('buscar')->toString(), $request->integer('pagina', 1)),
            'buscar' => $request->string('buscar')->toString()]);
    }

    public function create(): View
    {
        return view('compras.proveedores.form', ['proveedor' => new Proveedor]);
    }

    public function edit(string $proveedor): View
    {
        return view('compras.proveedores.form', ['proveedor' => $this->proveedores->detalle($proveedor)]);
    }

    public function show(string $proveedor): View
    {
        return view('compras.proveedores.show', ['proveedor' => $this->proveedores->detalle($proveedor)]);
    }

    public function store(GuardarProveedorRequest $request): RedirectResponse
    {
        return $this->guardar($request);
    }

    public function update(GuardarProveedorRequest $request, string $proveedor): RedirectResponse
    {
        return $this->guardar($request, $proveedor);
    }

    private function guardar(GuardarProveedorRequest $request, ?string $id = null): RedirectResponse
    {
        try {
            $proveedor = $this->proveedores->guardar($request->validated(), $request->user(), $id);
        } catch (QueryException $error) {
            Log::error('No se pudo guardar el proveedor.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar el proveedor. Revisa los datos e inténtalo nuevamente.']);
        }

        return to_route('compras.proveedores.show', $proveedor)->with('status', 'Proveedor guardado correctamente.');
    }
}
