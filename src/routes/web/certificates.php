<?php

use App\Http\Controllers\Maintenance\Certificates\AcmeCertificateController;
use App\Http\Controllers\Maintenance\Certificates\AcmeHttpChallengeController;
use App\Http\Controllers\Maintenance\Certificates\CertificateManagementController;
use App\Http\Controllers\Maintenance\Certificates\CreateCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\DeployCertificateController;
use App\Http\Controllers\Maintenance\Certificates\DownloadCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\FulfillCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\ImportCertificateController;
use Illuminate\Support\Facades\Route;

Route::get('/.well-known/acme-challenge/{token}', AcmeHttpChallengeController::class)
    ->where('token', '[A-Za-z0-9_-]+')
    ->name('acme.http-challenge');

Route::middleware('auth.secure')->prefix('administration')->name('admin.')->group(function () {
    Route::get('certificates', CertificateManagementController::class)
        ->name('certificates.index');

    Route::post('certificates/renewal', [CertificateManagementController::class, 'updateRenewal'])
        ->name('certificates.renewal');

    Route::post('certificates/acme/request', [AcmeCertificateController::class, 'requestLetsEncrypt'])
        ->name('certificates.acme.request');

    Route::post('certificates/acme/account', [AcmeCertificateController::class, 'registerAccount'])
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
});
