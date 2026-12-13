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
            'System' => $this->systemMenu(),
            'Security' => $this->securityMenu(),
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
    protected function systemMenu(): array
    {
        return [
            $this->item(
                'System Status',
                'temperature-three-quarters',
                'maint.status.index'
            ),
            $this->item(
                'Backups',
                'fa-hdd',
                'maint.backups.index'
            ),
        ];
    }

    /**
     * Security and SSL Certificate
     */
    protected function securityMenu(): array
    {
        return [
            $this->item(
                'SSL Certificates',
                'fa-lock',
                'admin.certificates.index'
            ),
        ];
    }
}
