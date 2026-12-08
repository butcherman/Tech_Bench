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
        ]);
    }

    /**
     * Logging
     */
    protected function loggingMenu(): array
    {
        // $menu = [];

        // if ($this->can('View Logs')) {
        //     $menu[] = $this->item(
        //         'View Logs',
        //         'bug',
        //         'maint.logs.index',
        //     );
        // }

        // if ($this->can('Manage Log Settings')) {
        //     $menu[] = $this->item(
        //         'Log Settings',
        //         'wrench',
        //         'maint.logs.settings.show',
        //     );
        // }

        // return $menu;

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
     * Determine whether the current user has a permission.
     */
    protected function can(string $permission): bool
    {
        return $this->checkPermission($this->user, $permission);
    }
}
