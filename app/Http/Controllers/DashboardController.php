<?php

namespace App\Http\Controllers;

use App\Services\PanelResumenService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, PanelResumenService $panel): View
    {
        $user = $request->user();
        if (! $user->isAdministrator()) {
            return view('cuenta.inicio', ['user' => $user]);
        }

        return view('dashboard', [
            'user' => $user->loadMissing(['empleado', 'rol']),
            'resumen' => $panel->resumen(),
        ]);
    }
}
