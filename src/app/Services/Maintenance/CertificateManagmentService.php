<?php

namespace App\Services\Maintenance;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;

class CertificateManagmentService
{
    /**
     * Return the default certificate profile for the Tech Bench
     */
    public function getDefaultProfile()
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
}
