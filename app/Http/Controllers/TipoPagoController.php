<?php

namespace App\Http\Controllers;

use App\Http\Requests\CambiarEstadoTipoPagoRequest;
use App\Http\Requests\CrearTipoPagoRequest;
use App\Http\Requests\EliminarTipoPagoRequest;
use App\Models\TipoPago;
use App\Services\TipoPagoAdministracionService;
use App\Services\VentaPagoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class TipoPagoController extends Controller
{
    public function __construct(private readonly TipoPagoAdministracionService $tipos) {}

    public function index(): View
    {
        return view('ventas.metodos-pago.index', $this->tipos->resumen());
    }

    public function store(CrearTipoPagoRequest $request): RedirectResponse
    {
        try {
            $tipo = $this->tipos->crear($request->validated('nombre'), $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo agregar el método de pago.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return to_route('ventas.metodos-pago.index')->withInput($request->only('nombre'))
                ->withErrors(['nombre' => 'No se pudo agregar el método de pago. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('ventas.metodos-pago.index')->with('status', 'Método '.VentaPagoService::etiqueta($tipo).' agregado y activo: ya se ofrece en Nueva venta.');
    }

    public function update(CambiarEstadoTipoPagoRequest $request, string $metodo): RedirectResponse
    {
        try {
            $tipo = $this->tipos->cambiarEstado($metodo, $request->validated('estado'), $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo cambiar el estado del método de pago.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return to_route('ventas.metodos-pago.index')->withErrors(['estado' => 'No se pudo cambiar el estado del método de pago. Inténtalo de nuevo.']);
        }

        return to_route('ventas.metodos-pago.index')
            ->with('status', 'Método '.VentaPagoService::etiqueta($tipo).($tipo->estado === TipoPago::ACTIVE_STATUS ? ' activado.' : ' desactivado: ya no se ofrece en las ventas nuevas.'));
    }

    public function destroy(EliminarTipoPagoRequest $request, string $metodo): RedirectResponse
    {
        try {
            $this->tipos->eliminar($metodo, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar el método de pago.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return to_route('ventas.metodos-pago.index')->withErrors(['eliminar' => 'No se pudo eliminar el método de pago. Comprueba si tiene pagos registrados.']);
        }

        return to_route('ventas.metodos-pago.index')->with('status', 'Método de pago sin pagos eliminado correctamente.');
    }
}
