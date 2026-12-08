<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarVentaRequest;
use App\Http\Requests\ConfirmarVentaRequest;
use App\Models\Cliente;
use App\Models\TipoPago;
use App\Services\ClienteVentaService;
use App\Services\VentaConfirmacionService;
use App\Services\VentaConsultaService;
use App\Services\VentaPagoService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VentaController extends Controller
{
    public function __construct(private readonly VentaConsultaService $consulta, private readonly VentaConfirmacionService $ventas,
        private readonly VentaPagoService $pagos, private readonly ClienteVentaService $clientes) {}

    public function index(BuscarVentaRequest $request): View
    {
        return view('ventas.index', ['ventas' => $this->consulta->listar($request->user(), $request->validated(), $request->integer('pagina', 1)), 'filtros' => $request->validated()]);
    }

    public function create(Request $request): View
    {
        $detalles = $request->old('detalles', []);
        $ids = is_array($detalles) ? array_filter(array_column($detalles, 'id_unidad_comercial'), static fn (mixed $v): bool => is_int($v) || (is_string($v) && ctype_digit($v))) : [];
        $errorCatalogo = null;
        $tipos = [];
        try {
            $tipos = $this->pagos->catalogo();
        } catch (ValidationException $error) {
            $errorCatalogo = array_values($error->errors())[0][0];
        }
        $mediosActivos = [];
        $mediosInactivos = [];
        foreach ($tipos as $codigo => $tipo) {
            if ($tipo->estado === TipoPago::ACTIVE_STATUS) {
                $mediosActivos[$codigo] = VentaPagoService::etiqueta($tipo);
            } else {
                $mediosInactivos[] = VentaPagoService::etiqueta($tipo);
            }
        }
        if ($errorCatalogo === null && $mediosActivos === []) {
            $errorCatalogo = 'Todos los métodos de pago están desactivados. Activa al menos uno en Métodos de pago antes de vender.';
        }
        $clientes = $this->clientes->registrados();
        $cliente = null;
        $id = $request->old('id_cliente');
        if (is_scalar($id) && ctype_digit((string) $id) && ! in_array((string) $id, array_column($clientes, 'id'), true)) {
            $cliente = Cliente::find($id);
        }

        return view('ventas.form', ['seleccionadas' => $this->consulta->seleccionadas(array_values($ids)), 'comprobante' => 'CAN-'.Str::ulid(),
            'tipos' => $tipos, 'mediosActivos' => $mediosActivos, 'mediosInactivos' => $mediosInactivos, 'errorCatalogo' => $errorCatalogo, 'clienteSeleccionado' => $cliente, 'clientes' => $clientes]);
    }

    public function presentaciones(BuscarVentaRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->consulta->presentaciones($request->string('buscar')->toString())]);
    }

    public function clientes(BuscarVentaRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->clientes->buscar($request->string('buscar')->toString())]);
    }

    public function show(Request $request, string $venta): View
    {
        return view('ventas.show', $this->consulta->detalle($request->user(), $venta));
    }

    public function comprobante(Request $request, string $venta): View
    {
        return view('ventas.comprobante', ['venta' => $this->consulta->comprobante($request->user(), $venta), 'emitido' => CarbonImmutable::now('America/La_Paz')]);
    }

    public function store(ConfirmarVentaRequest $request): RedirectResponse
    {
        try {
            $venta = $this->ventas->confirmar($request->validated(), $request->user());
        } catch (QueryException $error) {
            Log::error('No se pudo confirmar la venta.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'La venta no pudo confirmarse. Conserva el comprobante y revisa su estado antes de reintentar.']);
        }

        return to_route('ventas.show', $venta)->with('status', 'Venta confirmada. Inventario y pagos registrados en una sola operación.');
    }
}
