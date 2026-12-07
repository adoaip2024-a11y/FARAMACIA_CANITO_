<?php

namespace App\Http\Controllers;

use App\Http\Requests\CambiarEstadoTipoPagoRequest;
use App\Http\Requests\CrearTipoPagoRequest;
use App\Http\Requests\EliminarTipoPagoRequest;
use App\Models\TipoPago;
use App\Services\TipoPagoAdministracionService;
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
        $codigo = $request->validated('medio');
        try {
            $this->tipos->crear($codigo, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo crear el método de pago.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return to_route('ventas.metodos-pago.index')->withErrors(['medio' => 'No se pudo crear el método de pago. Revisa el listado antes de volver a intentarlo.']);
        }

        return to_route('ventas.metodos-pago.index')->with('status', TipoPagoAdministracionService::ETIQUETAS[$codigo].' creado y activo para las ventas.');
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
            ->with('status', 'Método '.$tipo->nombre.($tipo->estado === TipoPago::ACTIVE_STATUS ? ' activado.' : ' desactivado: ya no se ofrece en las ventas nuevas.'));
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
