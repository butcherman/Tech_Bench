<?php

use App\Http\Controllers\Maintenance\Certificates\AcmeCertificateController;
use App\Http\Controllers\Maintenance\Certificates\AcmeHttpChallengeController;
use App\Http\Controllers\Maintenance\Certificates\AddCertificateController;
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

Route::middleware('auth.secure')
    ->prefix('maintenance/certificates')
    ->name('admin.certificates.')
    ->group(function () {
        Route::get('/', CertificateManagementController::class)
            ->name('index')
            ->breadcrumb('Certificates', 'maint.index');

        Route::get('add', AddCertificateController::class)
            ->name('create')
            ->breadcrumb('Add Certificate', 'admin.certificates.index');

        Route::post('renewal', [
            CertificateManagementController::class,
            'updateRenewal',
        ])->name('renewal');

        Route::post('acme/request', [
            AcmeCertificateController::class,
            'requestLetsEncrypt',
        ])->name('acme.request');

        Route::post('acme/account', [
            AcmeCertificateController::class,
            'registerAccount',
        ])->name('acme.account');

        Route::post('acme/attempts/{attempt}/process-and-issue', [
            AcmeCertificateController::class,
            'processAndIssue',
        ])->whereNumber('attempt')
            ->name('acme.process-and-issue');

        Route::post('acme/attempts/{attempt}/verify-dns', [
            AcmeCertificateController::class,
            'verifyDns',
        ])->whereNumber('attempt')
            ->name('acme.verify-dns');

        Route::post('acme/attempts/{attempt}/acknowledge', [
            AcmeCertificateController::class,
            'acknowledge',
        ])->whereNumber('attempt')
            ->name('acme.acknowledge');

        Route::post('acme/attempts/{attempt}/finalize', [
            AcmeCertificateController::class,
            'finalize',
        ])->whereNumber('attempt')
            ->name('acme.finalize');

        Route::post('{certificate}/deploy', DeployCertificateController::class)
            ->name('deploy');

        Route::post('import', ImportCertificateController::class)
            ->name('import');

        Route::post('requests/{certificateRequest}/acme', [
            AcmeCertificateController::class,
            'createOrder',
        ])->whereNumber('certificateRequest')
            ->name('requests.acme');

        Route::post('requests', CreateCertificateRequestController::class)
            ->name('requests.store');

        Route::get(
            'requests/{certificateRequest}/download',
            DownloadCertificateRequestController::class
        )->name('requests.download');

        Route::post(
            'requests/{certificateRequest}/fulfill',
            FulfillCertificateRequestController::class
        )->whereNumber('certificateRequest')
            ->name('requests.fulfill');
    });
