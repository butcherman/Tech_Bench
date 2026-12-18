<?php

namespace App\Services\Certificates;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CertificateDeploymentService
{
    public function __construct(
        protected SidecarCertificateClient $sidecar,
    ) {}

    /**
     * Install and activate a validated certificate for the Tech Bench web service.
     *
     * The existing active certificate is not changed until Sidecar confirms that
     * the replacement has been installed successfully.
     */
    public function deploy(Certificate $certificate): Certificate
    {
        return app(CertificateDeploymentLock::class)->run(
            fn (): Certificate => $this->deployLocked($certificate),
        );
    }

    private function deployLocked(Certificate $certificate): Certificate
    {
        $certificate->loadMissing('profile');

        if ($certificate->status !== CertificateStatus::Valid) {
            throw new RuntimeException('Only validated certificates can be deployed.');
        }

        if (
            ! $certificate->not_before ||
            $certificate->not_before->isFuture() ||
            ! $certificate->expires_at ||
            $certificate->expires_at->isPast()
        ) {
            throw new RuntimeException('The certificate is not currently within its validity period.');
        }

        $disk = Storage::disk('security');

        try {
            $certificatePem = $disk->get($certificate->certificate_path);
            $encryptedPrivateKey = $disk->get($certificate->private_key_path);

            if (! is_string($certificatePem) || $certificatePem === '') {
                throw new RuntimeException('The certificate file is missing or empty.');
            }

            if (! is_string($encryptedPrivateKey) || $encryptedPrivateKey === '') {
                throw new RuntimeException('The encrypted private key is missing or empty.');
            }

            $privateKeyPem = Crypt::decryptString($encryptedPrivateKey);

            if ($privateKeyPem === '') {
                throw new RuntimeException('The decrypted private key is empty.');
            }

            $chainPem = null;

            if ($certificate->chain_path) {
                $chainPem = $disk->get($certificate->chain_path);

                if (! is_string($chainPem) || $chainPem === '') {
                    throw new RuntimeException('The intermediate certificate chain is missing or empty.');
                }
            }

            $this->sidecar->install($certificatePem, $privateKeyPem, $chainPem);
        } catch (Throwable $exception) {
            $certificate->profile->events()->create([
                'certificate_id' => $certificate->certificate_id,
                'event_type' => 'certificate.deployment_failed',
                'status' => 'failed',
                'message' => 'Certificate deployment failed. The currently active certificate was not changed.',
                'metadata' => [
                    'fingerprint' => $certificate->fingerprint,
                ],
            ]);

            throw new RuntimeException(
                'Certificate deployment failed. The currently active certificate was not changed.',
                previous: $exception,
            );
        }

        try {
            return DB::transaction(function () use ($certificate): Certificate {
                $now = now();

                Certificate::query()
                    ->where('profile_id', $certificate->profile_id)
                    ->where('status', CertificateStatus::Active->value)
                    ->where('certificate_id', '!=', $certificate->certificate_id)
                    ->update([
                        'status' => CertificateStatus::Superseded->value,
                        'deactivated_at' => $now,
                        'updated_at' => $now,
                    ]);

                $certificate->forceFill([
                    'status' => CertificateStatus::Active,
                    'installed_at' => $now,
                    'activated_at' => $now,
                    'deactivated_at' => null,
                ])->save();

                $certificate->profile->events()->create([
                    'certificate_id' => $certificate->certificate_id,
                    'event_type' => 'certificate.deployed',
                    'status' => 'success',
                    'message' => 'The certificate was installed and activated for the Tech Bench web service.',
                    'metadata' => [
                        'target' => 'tech-bench-web',
                        'fingerprint' => $certificate->fingerprint,
                    ],
                ]);

                return $certificate->fresh();
            });
        } catch (Throwable $exception) {
            // Sidecar has already activated the certificate. Make the split state
            // explicit rather than implying that the previous certificate remains active.
            try {
                $certificate->profile->events()->create([
                    'certificate_id' => $certificate->certificate_id,
                    'event_type' => 'certificate.deployment_state_sync_failed',
                    'status' => 'warning',
                    'message' => 'Sidecar installed the certificate, but Tech Bench could not save the activation state. Reconcile certificate status before another deployment.',
                    'metadata' => [
                        'target' => 'tech-bench-web',
                        'fingerprint' => $certificate->fingerprint,
                    ],
                ]);
            } catch (Throwable) {
                // Preserve the original persistence failure.
            }

            throw new RuntimeException(
                'Sidecar installed the certificate, but Tech Bench could not save its activation state. Reconciliation is required.',
                previous: $exception,
            );
        }
    }
}
