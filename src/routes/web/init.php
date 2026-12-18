<?php

use App\Http\Controllers\Init\RestoreBackupController;
use App\Http\Controllers\Init\SaveSetupController;
use App\Http\Controllers\Init\SaveStepController;
use App\Http\Controllers\Init\StepFiveController;
use App\Http\Controllers\Init\StepFourController;
use App\Http\Controllers\Init\StepOneController;
use App\Http\Controllers\Init\StepThreeController;
use App\Http\Controllers\Init\StepTwoController;
use App\Http\Controllers\Maintenance\Backup\RestoreBackupController as RestoreProper;
use App\Http\Middleware\CheckForInit;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'init'])
    ->withoutMiddleware(CheckForInit::class)
    ->prefix('first-time-setup')
    ->name('init.')
    ->group(function () {
        Route::inertia('/', 'Init/Welcome')->name('welcome');

        Route::get('application-settings', StepOneController::class)->name('step-1');
        Route::get('email-settings', StepTwoController::class)->name('step-2');
        Route::get('security', StepThreeController::class)->name('step-3');
        Route::get('administrator-account', StepFourController::class)
            ->name('step-4');
        Route::get('verify-information', StepFiveController::class)
            ->name('step-5');
        Route::inertia('finish', 'Init/Finish', ['step' => 6])
            ->name('finish')
            ->withoutMiddleware('init');

        Route::put('application-settings', SaveStepController::class)
            ->name('step-1.submit');
        Route::put('email-settings', SaveStepController::class)
            ->name('step-2.submit');
        Route::put('security', SaveStepController::class)
            ->name('step-3.submit');
        Route::put('administrator-account/{user}', SaveStepController::class)
            ->name('step-4.submit');
        Route::put('verify-information', SaveStepController::class)
            ->name('step-5.submit');

        Route::get('save-setup', SaveSetupController::class)
            ->name('save-setup');

        Route::controller(RestoreBackupController::class)->name('restore.')->group(function () {
            Route::get('restore-backup', 'create')->name('create');
            Route::post('restore-backup', 'store')->name('store');
            Route::get('restore-backup/latest', 'show')->name('show');
        });

        Route::put('restore-backup', RestoreProper::class)->name('restore.complete');
    });
