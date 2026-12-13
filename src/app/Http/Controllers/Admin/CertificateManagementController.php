<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CertificateStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Models\CertificateRequest;
use Illuminate\Http\Request;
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

        return Inertia::render('Admin/Security/Certificates', [
            'profile' => $profile ? [
                'name' => $profile->name,
                'identifier' => $profile->identifier,
                'consumer' => $profile->consumer,
            ] : null,
            'activeCertificate' => $active ? $this->certificateData($active) : null,
            'certificates' => $certificates->map(
                fn (Certificate $certificate) => $this->certificateData($certificate)
            )->values(),
            'canDeploy' => true,
            'defaultHostname' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: '',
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
