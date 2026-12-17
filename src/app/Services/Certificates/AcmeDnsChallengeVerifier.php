<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateRequest;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AcmeDnsChallengeVerifier
{
    public function __construct(
        private readonly DnsTxtRecordResolver $resolver,
    ) {}

    /**
     * Verify every pending DNS-01 challenge in one bounded user-triggered action.
     *
     * @return array<int, string> Verified DNS record names.
     */
    public function verify(CertificateAcmeAttempt $attempt): array
    {
        if ($attempt->status !== CertificateAcmeAttemptStatus::PendingChallenge) {
            throw new RuntimeException('Only pending ACME attempts can have DNS challenges verified.');
        }

        if ($attempt->challenge_type !== CertificateAcmeChallengeType::Dns01) {
            throw new RuntimeException('DNS verification is only available for DNS-01 challenges.');
        }

        try {
            if ($attempt->expires_at && $attempt->expires_at->isPast()) {
                throw new RuntimeException('The ACME challenge has expired. Start a new certificate request.');
            }

            $challenges = $attempt->challenges;

            if (! is_array($challenges) || $challenges === []) {
                throw new RuntimeException('The ACME attempt does not contain prepared DNS challenges.');
            }

            $verified = [];

            foreach ($challenges as $index => $challenge) {
                if (! is_array($challenge)) {
                    throw new RuntimeException('The ACME attempt contains an invalid DNS challenge.');
                }

                if (($challenge['status'] ?? null) === 'verified') {
                    $verified[] = $challenge['record_name'];
                    continue;
                }

                if (($challenge['status'] ?? null) !== 'pending') {
                    continue;
                }

                $recordName = $challenge['record_name'] ?? null;
                $expectedValue = $challenge['value'] ?? null;

                if (
                    ! is_string($recordName) ||
                    ! preg_match('/^_acme-challenge\.[a-z0-9.-]+$/i', $recordName) ||
                    ! is_string($expectedValue) ||
                    ! preg_match('/^[A-Za-z0-9_-]+$/', $expectedValue)
                ) {
                    throw new RuntimeException('The ACME attempt contains an invalid DNS challenge.');
                }

                if (! $this->recordIsPresent($recordName, $expectedValue)) {
                    throw new RuntimeException(
                        'The required DNS TXT record is missing or does not contain the expected value: '.$recordName
                    );
                }

                $challenges[$index]['status'] = 'verified';
                $verified[] = $recordName;
            }

            if ($verified === []) {
                throw new RuntimeException('The ACME attempt has no pending DNS challenges to verify.');
            }

            $attempt->forceFill(['challenges' => $challenges])->save();

            return array_values(array_unique($verified));
        } catch (Throwable $exception) {
            DB::transaction(function () use ($attempt, $exception): void {
                $lockedAttempt = CertificateAcmeAttempt::query()
                    ->lockForUpdate()
                    ->find($attempt->getKey());

                if (! $lockedAttempt) {
                    return;
                }

                if ($lockedAttempt->status === CertificateAcmeAttemptStatus::PendingChallenge) {
                    $lockedAttempt->forceFill([
                        'status' => CertificateAcmeAttemptStatus::Failed,
                        'failure_code' => 'dns_challenge_verification_failed',
                        'failure_message' => $exception->getMessage(),
                        'completed_at' => now(),
                    ])->save();
                }

                $request = $lockedAttempt->certificateRequest;

                if (
                    $lockedAttempt->status === CertificateAcmeAttemptStatus::Failed &&
                    $request?->renewal_of_certificate_id !== null
                ) {
                    CertificateRequest::query()
                        ->whereKey($request->request_id)
                        ->where('status', CertificateRequestStatus::Pending->value)
                        ->update([
                            'status' => CertificateRequestStatus::Failed->value,
                            'completed_at' => now(),
                        ]);
                }
            });

            $attempt->refresh();

            throw $exception;
        }
    }

    private function recordIsPresent(string $recordName, string $expectedValue): bool
    {
        $attempts = min(5, max(1, (int) config('certificate-management.acme.dns_verification_attempts', 3)));
        $delayMilliseconds = min(5000, max(0, (int) config('certificate-management.acme.dns_verification_delay_ms', 2000)));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            foreach ($this->resolver->records($recordName) as $value) {
                if (is_string($value) && hash_equals($expectedValue, $value)) {
                    return true;
                }
            }

            if ($attempt < $attempts && $delayMilliseconds > 0) {
                usleep($delayMilliseconds * 1000);
            }
        }

        return false;
    }
}
