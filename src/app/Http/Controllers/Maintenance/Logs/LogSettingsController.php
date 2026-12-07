<?php

namespace App\Http\Controllers\Maintenance\Logs;

use App\Http\Controllers\Controller;
use App\Http\Requests\Maintenance\LogSettingsRequest;
use App\Services\Maintenance\LogUtilitiesService;
use App\Traits\AllowTrait;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class LogSettingsController extends Controller
{
    use AllowTrait;

    public function __construct(protected LogUtilitiesService $svc) {}

    /**
     * Display the log settings form.
     */
    public function show(Request $request): Response
    {
        if (! $this->checkPermission($request->user(), 'View Logs')) {
            abort(403);
        }

        return Inertia::render(
            'Maintenance/Logs/Settings',
            $this->svc->getLogSettings()
        );
    }

    /**
     * Update the log settings
     */
    public function update(LogSettingsRequest $request): RedirectResponse
    {
        $this->svc->updateLogSettings($request->safe()->collect());

        Log::info('Log settings updated by '.$request->user()->username);

        return back()->with('success', __('admin.logging.updated'));
    }
}
