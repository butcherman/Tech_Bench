<?php

namespace App\Http\Controllers\Maintenance;

use App\Actions\Maintenance\BuildMaintenanceMenu;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MaintenanceIndexController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, BuildMaintenanceMenu $svc)
    {
        $this->authorize('update', AppSettings::class);

        return Inertia::render('Maintenance/Index', [
            'menu' => fn () => $svc($request->user()),
        ]);
    }
}
