<?php

namespace App\Actions\Maintenance;

use App\Models\User;
use App\Traits\AllowTrait;
use App\Traits\BuildMenuTrait;

class BuildMaintenanceMenu
{
    use AllowTrait;
    use BuildMenuTrait;

    protected User $user;

    /**
     * Build the Maintenance menu based on the user's permissions
     * and enabled application features.
     */
    public function __invoke(User $user): array
    {
        $this->user = $user;

        return array_filter([
            'Logging' => $this->loggingMenu(),
            'Backups' => $this->backupMenu(),
        ]);
    }

    /**
     * Logging
     */
    protected function loggingMenu(): array
    {
        return [
            $this->item(
                'View Logs',
                'bug',
                'maint.logs.index',
            ),
            $this->item(
                'Log Settings',
                'wrench',
                'maint.logs.settings.show',
            ),
        ];
    }

    /**
     * System Backups
     */
    protected function backupMenu(): array
    {
        return [
            $this->item(
                'Backups',
                'fa-hdd',
                'maint.backups.index'
            ),
        ];
    }

    /**
     * Determine whether the current user has a permission.
     */
    protected function can(string $permission): bool
    {
        return $this->checkPermission($this->user, $permission);
    }
}
