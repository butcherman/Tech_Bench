<?php

use App\Http\Controllers\Admin\AdminIndexController;
use App\Http\Controllers\Admin\AcmeCertificateController;
use App\Http\Controllers\Admin\ApplicationConfigurationController;
use App\Http\Controllers\Admin\CertificateManagementController;
use App\Http\Controllers\Admin\CreateCertificateRequestController;
use App\Http\Controllers\Admin\DownloadCertificateRequestController;
use App\Http\Controllers\Admin\DeployCertificateController;
use App\Http\Controllers\Admin\ImportCertificateController;
use App\Http\Controllers\Admin\FulfillCertificateRequestController;
use App\Http\Controllers\Admin\EmailSettingsController;
use App\Http\Controllers\Admin\LogoController;
use App\Http\Controllers\Admin\SendTestEmailController;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;

/*
|-------------------------------------------------------------------------------
| System Administration Routes
| /administration
|-------------------------------------------------------------------------------
*/

Route::middleware('auth.secure')->prefix('administration')->name('admin.')->group(function () {
    Route::get('certificates', CertificateManagementController::class)
        ->name('certificates.index');

    Route::post('certificates/renewal', [CertificateManagementController::class, 'updateRenewal'])
        ->name('certificates.renewal');

    Route::post('certificates/acme/request', [AcmeCertificateController::class, 'requestLetsEncrypt'])\n        ->name('certificates.acme.request');\n\n    Route::post('certificates/acme/account', [AcmeCertificateController::class, 'registerAccount'])
        ->name('certificates.acme.account');

    Route::post('certificates/requests/{certificateRequest}/acme', [AcmeCertificateController::class, 'createOrder'])
        ->whereNumber('certificateRequest')
        ->name('certificates.requests.acme');

    Route::post('certificates/acme/attempts/{attempt}/process-and-issue', [AcmeCertificateController::class, 'processAndIssue'])
        ->whereNumber('attempt')
        ->name('certificates.acme.process-and-issue');

    Route::post('certificates/acme/attempts/{attempt}/verify-dns', [AcmeCertificateController::class, 'verifyDns'])
        ->whereNumber('attempt')
        ->name('certificates.acme.verify-dns');

    Route::post('certificates/acme/attempts/{attempt}/acknowledge', [AcmeCertificateController::class, 'acknowledge'])
        ->whereNumber('attempt')
        ->name('certificates.acme.acknowledge');

    Route::post('certificates/acme/attempts/{attempt}/finalize', [AcmeCertificateController::class, 'finalize'])
        ->whereNumber('attempt')
        ->name('certificates.acme.finalize');

    Route::post('certificates/{certificate}/deploy', DeployCertificateController::class)
        ->name('certificates.deploy');

    Route::post('certificates/import', ImportCertificateController::class)
        ->name('certificates.import');

    Route::post('certificates/requests', CreateCertificateRequestController::class)
        ->name('certificates.requests.store');

    Route::get('certificates/requests/{certificateRequest}/download', DownloadCertificateRequestController::class)
        ->name('certificates.requests.download');

    Route::post('certificates/requests/{certificateRequest}/fulfill', FulfillCertificateRequestController::class)
        ->whereNumber('certificateRequest')
        ->name('certificates.requests.fulfill');

    Route::get('/', AdminIndexController::class)
        ->name('index')
        ->breadcrumb('Administration');

    /*
    |---------------------------------------------------------------------------
    | Application Logo
    | /administration/logo
    |---------------------------------------------------------------------------
    */
    Route::controller(LogoController::class)->group(function () {
        Route::get('logo', 'edit')
            ->name('logo.edit')
            ->breadcrumb('Logo', 'admin.index');
        Route::post('logo', 'update')
            ->name('logo.update');
        Route::delete('logo', 'destroy')
            ->name('logo.destroy');
    });

    /*
    |---------------------------------------------------------------------------
    | Basic App Settings
    | /administration/configuration
    |---------------------------------------------------------------------------
    */
    Route::controller(ApplicationConfigurationController::class)->group(function () {
        Route::get('configuration', 'edit')
            ->name('basic-settings.edit')
            ->breadcrumb('Application Configuration', 'admin.index');
        Route::put('configuration', 'update')
            ->name('basic-settings.update');
    });

    /*
    |---------------------------------------------------------------------------
    | Email Settings
    | /administration/email-settings
    |---------------------------------------------------------------------------
    */
    Route::controller(EmailSettingsController::class)->group(function () {
        Route::get('email-settings', 'edit')
            ->name('email-settings.edit')
            ->breadcrumb('Email Settings', 'admin.index');
        Route::put('email-settings', 'update')
            ->name('email-settings.update');
    });

});

Route::put('test-email', SendTestEmailController::class)
    ->name('admin.test-email')
    ->middleware(Authenticate::class);
