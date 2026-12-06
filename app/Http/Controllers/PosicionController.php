<?php

namespace App\Http\Controllers;

use App\Http\Requests\EliminarUbicacionRequest;
use App\Http\Requests\GuardarPosicionRequest;
use App\Models\Posicion;
use App\Services\UbicacionAdministracionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class PosicionController extends Controller
{
    public function __construct(private readonly UbicacionAdministracionService $ubicaciones) {}

    public function create(string $estante, string $fila): View
    {
        $padre = $this->ubicaciones->fila($estante, $fila);

        return view('inventario.ubicaciones.form', ['nivel' => 'posicion', 'registro' => new Posicion, 'estante' => $padre->estante, 'fila' => $padre]);
    }

    public function edit(string $estante, string $fila, string $posicion): View
    {
        $registro = $this->ubicaciones->posicion($estante, $fila, $posicion);

        return view('inventario.ubicaciones.form', ['nivel' => 'posicion', 'registro' => $registro, 'estante' => $registro->fila->estante, 'fila' => $registro->fila]);
    }

    /** Tras registrar una posición vuelve al mismo formulario para cargar la siguiente de la fila. */
    public function store(GuardarPosicionRequest $request, string $estante, string $fila): RedirectResponse
    {
        try {
            $posicion = $this->ubicaciones->guardarPosicion($estante, $fila, $request->validated(), $request->user());
        } catch (PDOException $error) {
            return $this->falloAlGuardar($request, $error);
        }

        return to_route('inventario.ubicaciones.posiciones.create', ['estante' => $estante, 'fila' => $fila])
            ->with('status', 'Posición '.$posicion->codigo.' registrada. Puedes registrar la siguiente o volver al estante.');
    }

    public function update(GuardarPosicionRequest $request, string $estante, string $fila, string $posicion): RedirectResponse
    {
        try {
            $this->ubicaciones->guardarPosicion($estante, $fila, $request->validated(), $request->user(), $posicion);
        } catch (PDOException $error) {
            return $this->falloAlGuardar($request, $error);
        }

        return to_route('inventario.ubicaciones.estantes.show', $estante)->withFragment('fila-'.$fila)->with('status', 'Posición actualizada correctamente.');
    }

    public function destroy(EliminarUbicacionRequest $request, string $estante, string $fila, string $posicion): RedirectResponse
    {
        try {
            $this->ubicaciones->eliminarPosicion($estante, $fila, $posicion, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar la posición.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withErrors(['eliminar' => 'No se pudo eliminar la posición. Comprueba si tiene lotes registrados.']);
        }

        return to_route('inventario.ubicaciones.estantes.show', $estante)->withFragment('fila-'.$fila)->with('status', 'Posición eliminada correctamente.');
    }

    private function falloAlGuardar(GuardarPosicionRequest $request, PDOException $error): RedirectResponse
    {
        Log::error('No se pudo guardar la posición.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

        return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar la posición. Revisa la fila antes de volver a intentarlo.']);
    }
}
