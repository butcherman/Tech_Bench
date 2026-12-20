<?php

namespace App\Services\Certificates;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CertificateRenewalPlanner
{
    public function __construct(
        private readonly CertificateCsrService $csrService,
    ) {}

    /**
     * Create renewal CSRs for eligible active certificates.
     *
     * @return array{created: int, skipped: int}
     */
    public function plan(?Carbon $now = null): array
    {
        $now ??= now();
        $windowDays = max(1, (int) config('certificate-management.renewal.window_days', 30));
        $renewalCutoff = $now->copy()->addDays($windowDays);
        $results = ['created' => 0, 'skipped' => 0];

        CertificateProfile::query()
            ->where('renewal_enabled', true)
            ->with(['certificates' => function ($query) use ($now, $renewalCutoff): void {
                $query->where('source', CertificateSource::LetsEncrypt)
                    ->where('status', CertificateStatus::Active)
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '>', $now)
                    ->where('expires_at', '<=', $renewalCutoff)
                    ->orderBy('certificate_id');
            }])
            ->orderBy('profile_id')
            ->chunkById(100, function ($profiles) use ($now, &$results): void {
                foreach ($profiles as $profile) {
                    foreach ($profile->certificates as $certificate) {
                        $created = $this->planCertificate($profile, $certificate, $now);

                        if ($created) {
                            $results['created']++;
                        } else {
                            $results['skipped']++;
                        }
                    }
                }
            }, 'profile_id');

        return $results;
    }

    private function planCertificate(CertificateProfile $profile, Certificate $certificate, Carbon $now): bool
    {
        return DB::transaction(function () use ($profile, $certificate, $now): bool {
            $lockedCertificate = Certificate::query()
                ->whereKey($certificate->certificate_id)
                ->lockForUpdate()
                ->first();

            if (
                ! $lockedCertificate ||
                $lockedCertificate->source !== CertificateSource::LetsEncrypt ||
                $lockedCertificate->status !== CertificateStatus::Active ||
                ! $lockedCertificate->expires_at ||
                $lockedCertificate->expires_at->lte($now) ||
                $lockedCertificate->expires_at->gt($now->copy()->addDays(
                    max(1, (int) config('certificate-management.renewal.window_days', 30))
                ))
            ) {
                return false;
            }

            $hasPendingRenewal = $lockedCertificate->renewalRequests()
                ->where('status', CertificateRequestStatus::Pending)
                ->exists();

            if ($hasPendingRenewal) {
                return false;
            }

            $request = null;

            try {
                $key = $this->keyParameters($lockedCertificate);
                $subject = $this->csrSubject($lockedCertificate);

                $request = $this->csrService->create($profile, [
                    'common_name' => $lockedCertificate->common_name,
                    'sans' => $lockedCertificate->sans ?: [$lockedCertificate->common_name],
                    'subject' => $subject,
                    ...$key,
                ]);

                $request->forceFill([
                    'renewal_of_certificate_id' => $lockedCertificate->certificate_id,
                ])->save();

                $wildcard = collect($request->sans)->contains(
                    fn (string $name): bool => str_starts_with($name, '*.')
                );

                $profile->events()->create([
                    'certificate_id' => $lockedCertificate->certificate_id,
                    'request_id' => $request->request_id,
                    'event_type' => 'certificate.renewal_requested',
                    'status' => 'pending',
                    'message' => 'A renewal certificate signing request was generated.',
                    'metadata' => [
                        'renewal_of_certificate_id' => $lockedCertificate->certificate_id,
                        'expires_at' => $lockedCertificate->expires_at->toIso8601String(),
                        'renewal_window_days' => (int) config('certificate-management.renewal.window_days', 30),
                        'challenge_type' => $wildcard ? 'dns-01' : 'http-01',
                        'customer_action_required' => $wildcard,
                    ],
                ]);

                return true;
            } catch (Throwable $exception) {
                if ($request !== null) {
                    Storage::disk('security')->deleteDirectory(dirname($request->csr_path));
                }

                throw $exception;
            }
        });
    }

    /**
     * Generate a new key using the existing certificate's key type and size.
     * Unsupported EC curves fail closed rather than silently changing type.
     *
     * @return array{key_algorithm: string, key_size?: int, curve?: string}
     */
    private function keyParameters(Certificate $certificate): array
    {
        $pem = Storage::disk('security')->get($certificate->certificate_path);

        if (! is_string($pem) || $pem === '') {
            throw new RuntimeException('The active certificate file is missing; renewal cannot be planned.');
        }

        $x509 = openssl_x509_read($pem);

        if ($x509 === false) {
            throw new RuntimeException('The active certificate could not be parsed to determine its public-key algorithm.');
        }

        $publicKey = openssl_pkey_get_public($x509);
        $details = $publicKey ? openssl_pkey_get_details($publicKey) : false;

        if (! is_array($details)) {
            throw new RuntimeException('The active certificate public-key details could not be read.');
        }

        if ($details['type'] === OPENSSL_KEYTYPE_RSA && in_array($details['bits'] ?? null, [2048, 3072, 4096], true)) {
            return [
                'key_algorithm' => CertificateKeyAlgorithm::Rsa->value,
                'key_size' => $details['bits'],
            ];
        }

        if (
            $details['type'] === OPENSSL_KEYTYPE_EC &&
            ($details['ec']['curve_name'] ?? null) === 'prime256v1'
        ) {
            return [
                'key_algorithm' => CertificateKeyAlgorithm::Ecdsa->value,
                'curve' => 'prime256v1',
            ];
        }

        throw new RuntimeException('The active certificate uses a key algorithm or size that renewal does not currently support.');
    }

    private function csrSubject(Certificate $certificate): array
    {
        $subject = $certificate->subject ?? [];
        $mapping = [
            'C' => 'countryName',
            'ST' => 'stateOrProvinceName',
            'L' => 'localityName',
            'O' => 'organizationName',
            'OU' => 'organizationalUnitName',
            'emailAddress' => 'emailAddress',
        ];
        $result = [];

        foreach ($mapping as $source => $target) {
            if (isset($subject[$source]) && is_string($subject[$source]) && $subject[$source] !== '') {
                $result[$target] = $subject[$source];
            }
        }

        return $result;
    }
}
