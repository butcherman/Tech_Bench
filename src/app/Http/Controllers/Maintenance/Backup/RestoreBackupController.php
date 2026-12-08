<?php

namespace App\Http\Controllers\Maintenance\Backup;

use App\Http\Controllers\Controller;
use App\Http\Requests\Maintenance\RestoreBackupRequest;
use App\Jobs\Maintenance\RestoreBackupJob;
use App\Models\AppSettings;
use Inertia\Inertia;

class RestoreBackupController extends Controller
{
    /**
     * Restore a backup file.
     */
    public function __invoke(RestoreBackupRequest $request)
    {
        $this->authorize('update', AppSettings::class);

        RestoreBackupJob::dispatch($request->input('selected'))
            ->onQueue('backups');

        return Inertia::render('Maintenance/Backup/Restore');
    }
}
