<?php

namespace App\Http\Controllers;

use App\Http\Requests\EliminarUbicacionRequest;
use App\Http\Requests\GuardarFilaRequest;
use App\Models\Estante;
use App\Models\Fila;
use App\Services\UbicacionAdministracionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PDOException;

class FilaController extends Controller
{
    public function __construct(private readonly UbicacionAdministracionService $ubicaciones) {}

    public function create(string $estante): View
    {
        return view('inventario.ubicaciones.form', ['nivel' => 'fila', 'registro' => new Fila, 'estante' => Estante::query()->findOrFail($estante), 'fila' => null]);
    }

    public function edit(string $estante, string $fila): View
    {
        $registro = $this->ubicaciones->fila($estante, $fila);

        return view('inventario.ubicaciones.form', ['nivel' => 'fila', 'registro' => $registro, 'estante' => $registro->estante, 'fila' => $registro]);
    }

    public function store(GuardarFilaRequest $request, string $estante): RedirectResponse
    {
        return $this->guardar($request, $estante);
    }

    public function update(GuardarFilaRequest $request, string $estante, string $fila): RedirectResponse
    {
        return $this->guardar($request, $estante, $fila);
    }

    public function destroy(EliminarUbicacionRequest $request, string $estante, string $fila): RedirectResponse
    {
        try {
            $this->ubicaciones->eliminarFila($estante, $fila, $request->user());
        } catch (PDOException $error) {
            Log::error('No se pudo eliminar la fila.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withErrors(['eliminar' => 'No se pudo eliminar la fila. Comprueba si tiene posiciones registradas.']);
        }

        return to_route('inventario.ubicaciones.estantes.show', $estante)->with('status', 'Fila eliminada correctamente.');
    }

    private function guardar(GuardarFilaRequest $request, string $estante, ?string $id = null): RedirectResponse
    {
        try {
            $fila = $this->ubicaciones->guardarFila($estante, $request->validated(), $request->user(), $id);
        } catch (PDOException $error) {
            Log::error('No se pudo guardar la fila.', ['tipo' => $error::class, 'codigo' => (string) $error->getCode()]);

            return back()->withInput($request->except(['_token', '_method']))->withErrors(['guardar' => 'No se pudo guardar la fila. Revisa el estante antes de volver a intentarlo.']);
        }

        return to_route('inventario.ubicaciones.estantes.show', $estante)->withFragment('fila-'.$fila->getKey())
            ->with('status', $id === null ? 'Fila registrada. Ahora puedes agregar sus posiciones.' : 'Fila actualizada correctamente.');
    }
}
