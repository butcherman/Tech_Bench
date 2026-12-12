<?php

namespace App\Http\Controllers\Init;

use App\Actions\Maintenance\ProcessUploadedBackup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Maintenance\UploadBackupRequest;
use App\Models\AppSettings;
use App\Services\Maintenance\BackupService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class RestoreBackupController extends Controller
{
    public function __construct(
        protected ProcessUploadedBackup $action,
        protected BackupService $svc
    ) {}

    /**
     * Show form to upload a backup file
     */
    public function create(): Response
    {
        $this->authorize('update', AppSettings::class);

        return Inertia::render('Init/Restore');
    }

    /**
     * Save an uploaded backup file.
     */
    public function store(UploadBackupRequest $request): RedirectResponse
    {
        try {
            ($this->action)($request->input('upload_id'));
        } catch (Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'File Uploaded');
    }

    /**
     * Get the name of the uploaded backup
     */
    public function show(): JsonResponse
    {
        return response()->json($this->svc->latest());
    }
}
