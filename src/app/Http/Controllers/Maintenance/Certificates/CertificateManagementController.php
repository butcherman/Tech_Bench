<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CertificateManagementController extends Controller
{
    public function __construct(protected CertificateService $svc) {}

    public function __invoke(): Response
    {
        $this->authorize('update', AppSettings::class);

        $profile = $this->svc->getDefaultProfile();
        $certificates = $this->svc->getProfileCertificates($profile);
        $active = $this->svc->getActiveCertificate($profile);

        return Inertia::render('Maintenance/Certificates/Index', [
            'activeCertificate' => $active ? $this->certificateData($active) : null,
            'canDeploy' => true,
            'certificateRequests' => $this->svc->getCsrRequests($profile),
            'deploymentEvents' => $this->svc->getProfileEvents($profile),
            'certificates' => $certificates->map(
                fn (Certificate $certificate) => $this->certificateData($certificate)
            )->values(),
            'acmeAttempts' => $this->svc->getAcmeAttempts($profile),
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
