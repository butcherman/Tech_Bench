<?php

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Http\Controllers\Maintenance\Certificates\AcmeCertificateController;
use App\Http\Controllers\Maintenance\Certificates\AcmeHttpChallengeController;
use App\Http\Controllers\Maintenance\Certificates\AddCertificateController;
use App\Http\Controllers\Maintenance\Certificates\CertificateManagementController;
use App\Http\Controllers\Maintenance\Certificates\CreateCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\DeployCertificateController;
use App\Http\Controllers\Maintenance\Certificates\DownloadCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\FulfillCertificateRequestController;
use App\Http\Controllers\Maintenance\Certificates\ImportCertificateController;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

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

// ////////////////////////////////////////////////////////////////////////////////////
Route::get('test-tmp', function () {
    $profile = CertificateProfile::query()
        ->where('identifier', 'tech-bench-web')
        ->first();

    $certificates = $profile
        ? $profile->certificates()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'valid' THEN 1 ELSE 2 END")
            ->orderByDesc('expires_at')
            ->get()
        : collect();

    $active = $certificates->first(
        fn (Certificate $certificate) => $certificate->status === CertificateStatus::Active
    );

    $directoryUrl = (string) config('certificate-management.acme.directory');
    $acmeAccount = CertificateAcmeAccount::query()
        ->where('directory_hash', hash('sha256', $directoryUrl))
        ->first();

    $acmeAttempts = $profile
        ? $profile->acmeAttempts()->with('certificateRequest.renewalOf')->latest()->get()
        : collect();

    $deploymentEvents = $profile
        ? $profile->events()
            ->whereIn('event_type', [
                'certificate.deployed',
                'certificate.deployment_failed',
                'certificate.deployment_state_sync_failed',
                'certificate.deployment_state_reconciled',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('event_id')
            ->limit(10)
            ->get()
            ->map(fn ($event) => [
                'id' => $event->event_id,
                'certificateId' => $event->certificate_id,
                'eventType' => $event->event_type,
                'status' => $event->status,
                'message' => $event->message,
                'createdAtLabel' => $event->created_at?->format('M j, Y g:i A'),
            ])
            ->values()
        : collect();

    return Inertia::render('Maintenance/Certificates/Test', [
        'profile' => $profile ? [
            'name' => $profile->name,
            'identifier' => $profile->identifier,
            'consumer' => $profile->consumer,
            'renewalEnabled' => (bool) $profile->renewal_enabled,
            'canEnableRenewal' => $certificates->contains(fn (Certificate $certificate) => $certificate->source === CertificateSource::LetsEncrypt
                && $certificate->status === CertificateStatus::Active
            ),
        ] : null,
        'activeCertificate' => $active ? $this->certificateData($active) : null,
        'deploymentEvents' => $deploymentEvents,
        'certificates' => [],
        'canDeploy' => true,
        'defaultHostname' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: '',
        'acmeEnabled' => (bool) config('certificate-management.acme.enabled'),
        'acmeAccount' => $acmeAccount ? [
            'status' => $acmeAccount->status,
            'contactEmail' => $acmeAccount->contact_email,
            'registeredAtLabel' => $acmeAccount->registered_at?->format('M j, Y g:i A'),
        ] : null,
        'acmeAttempts' => $acmeAttempts->map(
            fn (CertificateAcmeAttempt $attempt) => [
                'id' => $attempt->attempt_id,
                'requestId' => $attempt->request_id,
                'commonName' => $attempt->certificateRequest?->common_name,
                'renewalCertificate' => $attempt->certificateRequest?->renewalOf ? [
                    'id' => $attempt->certificateRequest->renewalOf->certificate_id,
                    'commonName' => $attempt->certificateRequest->renewalOf->common_name,
                    'expiresAtLabel' => $attempt->certificateRequest->renewalOf->expires_at?->format('M j, Y'),
                ] : null,
                'challengeType' => $attempt->challenge_type->value,
                'status' => $attempt->status->value,
                'challenges' => collect($attempt->challenges ?? [])->map(
                    fn (array $challenge) => [
                        'identifier' => $challenge['identifier'] ?? null,
                        'status' => $challenge['status'] ?? 'pending',
                        'recordName' => $challenge['record_name'] ?? null,
                        'path' => $challenge['path'] ?? null,
                        'value' => $challenge['value'] ?? null,
                        'expiresAt' => $challenge['expires_at'] ?? null,
                    ]
                )->values(),
                'failureMessage' => $attempt->failure_message,
                'expiresAtLabel' => $attempt->expires_at?->format('M j, Y g:i A'),
            ]
        )->values(),
        'certificateRequests' => $profile
            ? $profile->requests()->latest('requested_at')->get()->map(
                fn (CertificateRequest $certificateRequest) => [
                    'id' => $certificateRequest->request_id,
                    'commonName' => $certificateRequest->common_name,
                    'sans' => $certificateRequest->sans ?? [],
                    'algorithm' => $certificateRequest->key_algorithm->value === 'rsa'
                        ? 'RSA '.$certificateRequest->key_size
                        : 'ECDSA P-256',
                    'status' => $certificateRequest->status->value,
                    'requestedAtLabel' => $certificateRequest->requested_at?->format('M j, Y g:i A'),
                ]
            )->values()
            : collect(),
    ]);
});
