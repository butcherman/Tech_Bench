<?php

use App\Http\Controllers\Maintenance\Certificates\CertificateManagementController;
use App\Http\Controllers\Maintenance\Certificates\ImportCertificateController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth.secure')
    ->prefix('maintenance/certificates')
    ->name('maint.certs.')
    ->group(function () {
        /*
        |-----------------------------------------------------------------------
        | SSL Certificates
        | /maintenance/certificates
        |-----------------------------------------------------------------------
        */
        Route::post('/import-certificate', ImportCertificateController::class)
            ->name('import');

        Route::get('/', CertificateManagementController::class)
            ->name('index')
            ->breadcrumb('Certificates', 'maint.index');
    });
