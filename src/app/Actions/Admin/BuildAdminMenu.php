<?php

namespace App\\Actions\\Admin;

use App\\Features\\TechTipCommentFeature;
use App\\Models\\User;
use App\\Traits\\AllowTrait;
use App\\Traits\\BuildMenuTrait;

class BuildAdminMenu
{
    use AllowTrait;
    use BuildMenuTrait;

    protected User $user;

    /**
     * Build the Administration menu based on the user's
     * permissions and enabled application features.
     */
    public function __invoke(User $user): array
    {
        $this->user = $user;

        return array_filter([
            'Users & Access' => $this->usersAndAccess(),
            'Security' => $this->security(),
            'Application' => $this->application(),
        ]);
    }

    protected function security(): array
    {
        if (! $this->can('Manage Certificates')) {
            return [];
        }

        return [
            $this->item(
                'SSL Certificates',
                'fa-lock',
                'admin.certificates.index'
            ),
        ];
    }

    /**
     * Users, authentication, authorization and security.
     */
    protected function usersAndAccess(): array
    {
        $menu = [];

        if ($this->can('Manage Users')) {
            $menu[] = $this->item(
                'Users',
                'fas fa-user-edit',
                'admin.user.index'
            );

            $menu[] = $this->item(
                'Create User',
                'fas fa-user-plus',
                'admin.user.create'
            );

            $menu[] = $this->item(
                'Disabled Users',
                'fas fa-store-alt-slash',
                'admin.user.deactivated'
            );

            $menu[] = $this->item(
                'Password Policy',
                'fas fa-user-lock',
                'admin.user.password-policy.edit'
            );

            $menu[] = $this->item(
                'User Security Settings',
                'cog',
                'admin.user.user-settings.edit'
            );
        }

        if ($this->can('Manage Permissions')) {
            $menu[] = $this->item(
                'Roles & Permissions',
                'fas fa-users-cog',
                'admin.user-roles.index'
            );
        }

        return $menu;
    }

    /**
     * Application-wide configuration.
     */
    protected function application(): array
    {
        if (! $this->can('App Settings')) {
            return [];
        }

        return [
            $this->item(
                'Application Configuration',
                'fa-server',
                'admin.basic-settings.edit'
            ),

            $this->item(
                'Application Logo',
                'fa-image',
                'admin.logo.edit'
            ),

            $this->item(
                'Email Settings',
                'fas fa-envelope',
                'admin.email-settings.edit'
            ),
        ];
    }

    protected function can(string $permission): bool
    {
        return $this->checkPermission($this->user, $permission);
    }
}
