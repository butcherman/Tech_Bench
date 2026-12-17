<?php

namespace App\Services\Certificates;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CertificateDeploymentReconciler
{
    /**
     * Reconcile interrupted deployments only when the live NGINX leaf
     * fingerprint proves which certificate is currently being served.
     *
     * @return array{reconciled: int, pending: int, failed: int}
     */
    public function reconcile(): array
    {
        return app(CertificateDeploymentLock::class)->run(
            fn (): array => $this->reconcileLocked(),
        );
    }

    private function reconcileLocked(): array
    {
        $results = ['reconciled' => 0, 'pending' => 0, 'failed' => 0];

        $events = CertificateEvent::query()
            ->where('event_type', 'certificate.deployment_state_sync_failed')
            ->with(['certificate', 'profile'])
            ->orderBy('event_id')
            ->get();

        foreach ($events as $event) {
            if ($event->profile->events()
                ->where('event_type', 'certificate.deployment_state_reconciled')
                ->where('metadata->source_event_id', $event->event_id)
                ->exists()) {
                continue;
            }

            try {
                if (! $event->certificate instanceof Certificate) {
                    $results['pending']++;

                    continue;
                }

                $certificate = $event->certificate;

                if (
                    ! in_array($certificate->status, [CertificateStatus::Valid, CertificateStatus::Active], true) ||
                    ! $this->isCurrentlyValid($certificate)
                ) {
                    $results['pending']++;

                    continue;
                }

                $serverName = $this->verificationHostname($certificate);
                $liveFingerprint = app(SidecarCertificateClient::class)->liveFingerprint($serverName);

                if (
                    ! is_string($certificate->fingerprint) ||
                    ! hash_equals(strtolower($certificate->fingerprint), $liveFingerprint)
                ) {
                    $results['pending']++;

                    continue;
                }

                $reconciled = DB::transaction(function () use ($event, $certificate, $liveFingerprint): bool {
                    $lockedCertificate = Certificate::query()
                        ->whereKey($certificate->certificate_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (
                        ! in_array($lockedCertificate->status, [CertificateStatus::Valid, CertificateStatus::Active], true) ||
                        ! $this->isCurrentlyValid($lockedCertificate)
                    ) {
                        return false;
                    }

                    $now = now();

                    Certificate::query()
                        ->where('profile_id', $lockedCertificate->profile_id)
                        ->where('status', CertificateStatus::Active->value)
                        ->where('certificate_id', '!=', $lockedCertificate->certificate_id)
                        ->update([
                            'status' => CertificateStatus::Superseded->value,
                            'deactivated_at' => $now,
                            'updated_at' => $now,
                        ]);

                    $lockedCertificate->forceFill([
                        'status' => CertificateStatus::Active,
                        'installed_at' => $lockedCertificate->installed_at ?? $now,
                        'activated_at' => $lockedCertificate->activated_at ?? $now,
                        'deactivated_at' => null,
                    ])->save();

                    $event->profile->events()->create([
                        'certificate_id' => $lockedCertificate->certificate_id,
                        'event_type' => 'certificate.deployment_state_reconciled',
                        'status' => 'success',
                        'message' => 'Tech Bench reconciled certificate activation after confirming the live NGINX fingerprint.',
                        'metadata' => [
                            'target' => 'tech-bench-web',
                            'fingerprint' => $liveFingerprint,
                            'source_event_id' => $event->event_id,
                        ],
                    ]);

                    return true;
                });

                if ($reconciled) {
                    $results['reconciled']++;
                } else {
                    $results['pending']++;
                }
            } catch (Throwable $exception) {
                $results['failed']++;

                Log::warning('Certificate deployment reconciliation failed.', [
                    'event_id' => $event->event_id,
                    'certificate_id' => $event->certificate_id,
                    'exception' => $exception,
                ]);
            }
        }

        return $results;
    }

    private function isCurrentlyValid(Certificate $certificate): bool
    {
        return $certificate->not_before !== null
            && ! $certificate->not_before->isFuture()
            && $certificate->expires_at !== null
            && $certificate->expires_at->isFuture();
    }

    private function verificationHostname(Certificate $certificate): string
    {
        $names = array_merge($certificate->sans ?? [], [$certificate->common_name]);

        foreach ($names as $name) {
            if (! is_string($name)) {
                continue;
            }

            $hostname = strtolower(trim($name));

            if (str_starts_with($hostname, '*.')) {
                $hostname = 'certificate-check.'.substr($hostname, 2);
            }

            if (
                $hostname !== '' &&
                strlen($hostname) <= 253 &&
                preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $hostname)
            ) {
                return $hostname;
            }
        }

        throw new \RuntimeException('The certificate does not contain a DNS hostname suitable for live verification.');
    }
}
