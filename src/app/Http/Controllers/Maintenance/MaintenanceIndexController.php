<?php

namespace App\Http\Controllers\Maintenance;

use App\Actions\Maintenance\BuildMaintenanceMenu;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class MaintenanceIndexController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, BuildMaintenanceMenu $svc)
    {
        Gate::authorize('maintenance-link');

        return Inertia::render('Maintenance/Index', [
            'menu' => fn () => $svc($request->user()),
        ]);
    }
}
