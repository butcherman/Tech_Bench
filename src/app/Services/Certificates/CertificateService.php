<?php

namespace App\Services\Certificates;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;

class CertificateService
{
    /**
     * Get the default certificate profile for Tech Bench
     */
    public function getDefaultProfile(): CertificateProfile
    {
        return CertificateProfile::where('identifier', 'tech-bench-web')
            ->first();
    }

    /**
     * Get the list of certificates attached to the given profile
     */
    public function getProfileCertificates(CertificateProfile $profile)
    {
        return $profile->certificates()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'valid' THEN 1 ELSE 2 END")
            ->orderByDesc('expires_at')
            ->get();
    }

    /**
     * Get the active certificate for the given profile
     */
    public function getActiveCertificate(CertificateProfile $profile)
    {
        $certificates = $this->getProfileCertificates($profile);

        return $certificates->first(
            fn (Certificate $certificate) => $certificate->status === CertificateStatus::Active
        );
    }

    /**
     * Get the events attached to the given profile
     */
    public function getProfileEvents(CertificateProfile $profile)
    {
        return $profile->events()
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
            ->values();
    }

    /**
     * Get the pending CSR Requests for given profile
     */
    public function getCsrRequests(CertificateProfile $profile)
    {
        return $profile->requests()->latest('requested_at')->get()->map(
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
        )->values();
    }
}
