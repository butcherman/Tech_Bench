<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SocialiteController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\TwoFactorSetupController;
use App\Http\Middleware\TwoFactorSetupPendingMiddleware;
use Illuminate\Support\Facades\Route;

/*
|-------------------------------------------------------------------------------
| Authentication Routes not handled by Fortify
|-------------------------------------------------------------------------------
*/

Route::middleware(['guest', 'throttle:50,120'])->group(function () {
    Route::get('/', LoginController::class)->name('home');

    /*
    |---------------------------------------------------------------------------
    | Socialite Routes (Azure Login)
    |---------------------------------------------------------------------------
    */
    Route::controller(SocialiteController::class)->group(function () {
        Route::get('auth/redirect', 'redirectAuth')->name('azure-login');
        Route::get('auth/callback', 'callback')->name('azure-callback');
    });
});

Route::post('two-factor-challenge', [TwoFactorChallengeController::class, 'verify'])
    ->middleware([
        'guest:'.config('fortify.guard'),
        'throttle:two-factor',
    ])
    ->name('two-factor.login.store');

Route::middleware(TwoFactorSetupPendingMiddleware::class)
    ->prefix('two-factor-authentication/setup')
    ->controller(TwoFactorSetupController::class)
    ->name('two-factor.setup.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{method}', 'create')->name('create');
        Route::post('{method}', 'store')->name('store');
    });

Route::middleware('auth.secure')
    ->delete('{method}/{user}', [TwoFactorSetupController::class, 'destroy'])
    ->name('two-factor.setup.destroy');
