<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CertificateManagementController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $this->authorize('update', AppSettings::class);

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

        return Inertia::render('Admin/Security/Certificates', [
            'profile' => $profile ? [
                'name' => $profile->name,
                'identifier' => $profile->identifier,
                'consumer' => $profile->consumer,
                'renewalEnabled' => (bool) $profile->renewal_enabled,
                'canEnableRenewal' => $certificates->contains(fn (Certificate $certificate) =>
                    $certificate->source === CertificateSource::LetsEncrypt
                    && $certificate->status === CertificateStatus::Active
                ),
            ] : null,
            'activeCertificate' => $active ? $this->certificateData($active) : null,
            'deploymentEvents' => $deploymentEvents,
            'certificates' => $certificates->map(
                fn (Certificate $certificate) => $this->certificateData($certificate)
            )->values(),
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
    }

    public function updateRenewal(Request $request): RedirectResponse
    {
        $this->authorize('update', AppSettings::class);

        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->firstOrFail();

        if ($data['enabled'] && ! $profile->certificates()
            ->where('source', CertificateSource::LetsEncrypt)
            ->where('status', CertificateStatus::Active)
            ->exists()) {
            throw ValidationException::withMessages([
                'renewal' => "Automatic renewal requires an active Let's Encrypt certificate.",
            ]);
        }

        $profile->forceFill(['renewal_enabled' => (bool) $data['enabled']])->save();

        return redirect()->route('admin.certificates.index')->with(
            'success',
            $data['enabled'] ? "Automatic renewal is enabled for active Let's Encrypt certificates." : 'Automatic renewal is disabled.'
        );
    }

    private function certificateData(Certificate $certificate): array
    {
        return [
            'id' => $certificate->certificate_id,
            'commonName' => $certificate->common_name,
            'issuer' => $certificate->issuer,
            'source' => $certificate->source->value,
            'status' => $certificate->status->value,
            'fingerprint' => $certificate->fingerprint,
            'expiresAtLabel' => $certificate->expires_at?->format('M j, Y'),
            'activatedAtLabel' => $certificate->activated_at?->format('M j, Y g:i A'),
            'deployable' => $certificate->status === CertificateStatus::Valid
                && $certificate->not_before?->isFuture() === false
                && $certificate->expires_at?->isFuture() === true,
        ];
    }
}
