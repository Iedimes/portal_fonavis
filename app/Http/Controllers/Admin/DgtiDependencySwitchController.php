<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Dependency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DgtiDependencySwitchController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $user = Auth::user();
            if (!$user || !method_exists($user, 'isRealDgti') || !$user->isRealDgti()) {
                abort(403, 'Solo usuarios con dependencia real DGTI pueden cambiar la vista de dependencia.');
            }

            return $next($request);
        });
    }

    /**
     * Cambia temporalmente la vista de dependencia en la sesión del usuario DGTI.
     */
    public function switch(Request $request)
    {
        $validated = $request->validate([
            'dependency_id' => 'required|integer|exists:dependencies,id',
        ]);

        $dependencyId = (int) $validated['dependency_id'];

        if ($dependencyId === 7) {
            $request->session()->forget(AdminUser::SIMULATED_DEPENDENCY_SESSION_KEY);
        } else {
            $request->session()->put(AdminUser::SIMULATED_DEPENDENCY_SESSION_KEY, $dependencyId);
        }

        // Redirigir a la pantalla principal de la dependencia seleccionada para evitar 403 en rutas restringidas
        if ($dependencyId === 6) {
            return redirect('admin/project-has-expedientes');
        }

        return redirect('admin/projects');
    }

    /**
     * Restaura la vista original de DGTI (7).
     */
    public function reset(Request $request)
    {
        $request->session()->forget(AdminUser::SIMULATED_DEPENDENCY_SESSION_KEY);

        return redirect('admin/projects');
    }
}
