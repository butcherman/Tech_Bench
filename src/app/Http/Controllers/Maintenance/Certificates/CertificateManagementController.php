<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CertificateManagementController extends Controller
{
    public function __invoke(): Response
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

        return Inertia::render('Maintenance/Certificates/Index', [
            'activeCertificate' => $active ? $this->certificateData($active) : null,
            'deploymentEvents' => $deploymentEvents,
            'certificates' => $certificates->map(
                fn (Certificate $certificate) => $this->certificateData($certificate)
            )->values(),
            'canDeploy' => true,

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
