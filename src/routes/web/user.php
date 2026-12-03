<?php

use App\Exceptions\Auth\InitializeUserLinkMissingException;
use App\Http\Controllers\User\DisabledUserListController;
use App\Http\Controllers\User\InitializeUserController;
use App\Http\Controllers\User\PasswordPolicyController;
use App\Http\Controllers\User\RemoveDeviceTokenController;
use App\Http\Controllers\User\ResetTwoFaController;
use App\Http\Controllers\User\ResetUserPasswordController;
use App\Http\Controllers\User\UpdateUserAccountController;
use App\Http\Controllers\User\UpdateUserSettingsController;
use App\Http\Controllers\User\UserAdministrationController;
use App\Http\Controllers\User\UserPasswordController;
use App\Http\Controllers\User\UserRoleAdministrationController;
use App\Http\Controllers\User\UserSecuritySettingsController;
use App\Http\Controllers\User\UserSettingsController;
use App\Http\Middleware\CheckPasswordExpiration;
use App\Models\User;
use App\Models\UserRole;
use Glhd\Gretel\Routing\ResourceBreadcrumbs;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;

/*
|-------------------------------------------------------------------------------
| User Based Routes
|-------------------------------------------------------------------------------
*/

Route::middleware('auth.secure')->group(function () {

    /*
    |---------------------------------------------------------------------------
    | User Account Routes
    | /user
    |---------------------------------------------------------------------------
    */
    Route::prefix('user')->name('user.')->group(function () {
        Route::get('change-password', UserPasswordController::class)
            ->name('change-password.show')
            ->breadcrumb('Change Password', 'user.user-settings.show')
            ->withoutMiddleware(CheckPasswordExpiration::class);

        Route::get('user-settings', UserSettingsController::class)
            ->name('user-settings.show')
            ->breadcrumb('User Settings', 'dashboard');

        Route::put('user-account/{user}', UpdateUserAccountController::class)
            ->name('user-account.update');

        Route::put('user-settings/{user}', UpdateUserSettingsController::class)
            ->name('user-settings.update');

        Route::delete(
            'remove-device/{user}/{token}',
            RemoveDeviceTokenController::class
        )->name('remove-device');
    });

    /*
    |---------------------------------------------------------------------------
    | User Administration Routes
    | /administration
    |---------------------------------------------------------------------------
    */
    Route::prefix('administration')->name('admin.')->group(function () {

        /*
        |-----------------------------------------------------------------------
        | User Account Administration
        | /administration/users
        |-----------------------------------------------------------------------
        */
        Route::prefix('users')->name('user.')->group(function () {
            /*
            |-----------------------------------------------------------------------
            | Password Policy
            | /administration/users/password-policy
            |-----------------------------------------------------------------------
            */
            Route::controller(PasswordPolicyController::class)->group(function () {
                Route::get('password-policy', 'edit')
                    ->name('password-policy.edit')
                    ->breadcrumb('Password Policy', 'admin.user.index');
                Route::put('password-policy', 'update')
                    ->name('password-policy.update');
            });

            /*
            |---------------------------------------------------------------------------
            | User Administrative Settings
            | /administration/users/user-security-settings
            |---------------------------------------------------------------------------
            */
            Route::controller(UserSecuritySettingsController::class)->group(function () {
                Route::get('user-security-settings', 'edit')
                    ->name('user-settings.edit')
                    ->breadcrumb('User Security Settings', 'admin.user.index');
                Route::put('user-security-settings', 'update')
                    ->name('user-settings.update');
            });

            /*
            |---------------------------------------------------------------------------
            | User Administration
            | /administration/users/{user}/{action}
            |---------------------------------------------------------------------------
            */
            Route::get('{user}/restore', [UserAdministrationController::class, 'restore'])
                ->name('restore')
                ->withTrashed();

            Route::post('send-reset-password-link', [PasswordResetLinkController::class, 'store'])
                ->name('password-link');

            Route::put('{user}/reset-user-password', ResetUserPasswordController::class)
                ->name('reset-password');

            Route::get('deactivated-users', DisabledUserListController::class)
                ->name('deactivated')
                ->breadcrumb('Disabled Users', 'admin.user.index');

            Route::put('{user}/reset-2fa', ResetTwoFaController::class)
                ->name('two-factor.reset');
        });

        Route::resource('user', UserAdministrationController::class)
            ->breadcrumbs(function (ResourceBreadcrumbs $breadcrumbs) {
                $breadcrumbs->index('Users', 'admin.index')
                    ->create('New User')
                    ->show(fn (User $user) => $user->fullName)
                    ->edit('Edit Profile');
            })->withTrashed();

        /*
        |-----------------------------------------------------------------------
        | User Roles Administration
        | /administration/user-roles
        |-----------------------------------------------------------------------
        */
        Route::post('user-roles/create', [UserRoleAdministrationController::class, 'create'])
            ->name('user-roles.copy')
            ->breadcrumb('Build New Role', 'admin.user-roles.index');

        Route::resource('user-roles', UserRoleAdministrationController::class)
            ->breadcrumbs(function (ResourceBreadcrumbs $breadcrumbs) {
                $breadcrumbs->index('Roles and Permissions', 'admin.index')
                    ->create('Build New Role')
                    ->show(fn (UserRole $role) => $role->name)
                    ->edit('Modify Role');
            });
    });
});

/*
|-------------------------------------------------------------------------------
| Finish Setting Up User Account Routes
|-------------------------------------------------------------------------------
*/
Route::middleware('guest')->controller(InitializeUserController::class)->group(function () {
    Route::get('initialize-account/{token}', 'show')
        ->name('initialize')
        ->missing(function () {
            throw new InitializeUserLinkMissingException;
        });
    Route::post('initialize-account/{token}', 'update')
        ->name('initialize.update')
        ->missing(function () {
            throw new InitializeUserLinkMissingException;
        });
});
