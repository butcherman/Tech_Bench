<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAttempt;
use RuntimeException;
use Throwable;

class AcmeDnsIssuanceWorkflow
{
    public function __construct(
        private readonly AcmeDnsChallengeVerifier $dnsVerifier,
        private readonly AcmeAuthorizationService $authorizations,
        private readonly AcmeFinalizationService $finalization,
    ) {}

    /**
     * Process a user-triggered ACME issuance step without background polling.
     *
     * DNS records are checked once per attempt. Once verified, subsequent
     * clicks resume authorization or order finalization without rechecking DNS.
     *
     * @return array{status: string, certificate: ?Certificate}
     */
    public function process(CertificateAcmeAttempt $attempt): array
    {
        try {
            if ($attempt->status === CertificateAcmeAttemptStatus::PendingChallenge) {
                $challenges = $attempt->challenges;

                if (! is_array($challenges) || $challenges === []) {
                    throw new RuntimeException('The ACME attempt does not contain prepared challenges.');
                }

                if ($attempt->challenge_type === CertificateAcmeChallengeType::Dns01) {
                    $hasPendingDnsRecords = collect($challenges)->contains(
                        fn (mixed $challenge): bool => is_array($challenge)
                            && ($challenge['status'] ?? null) === 'pending',
                    );

                    if ($hasPendingDnsRecords) {
                        $this->dnsVerifier->verify($attempt);
                    }
                }

                $authorization = $this->authorizations->acknowledgeAndCheck($attempt);

                if ($authorization['status'] !== 'valid') {
                    return ['status' => 'authorization_pending', 'certificate' => null];
                }

                $attempt->refresh();
            }

            if ($attempt->status !== CertificateAcmeAttemptStatus::Processing) {
                throw new RuntimeException('Only pending or processing ACME attempts can continue issuance.');
            }

            $result = $this->finalization->finalize($attempt);

            return [
                'status' => $result['status'] === 'issued' ? 'issued' : 'issuance_pending',
                'certificate' => $result['certificate'],
            ];
        } catch (Throwable $exception) {
            $attempt->refresh();

            if ($attempt->status === CertificateAcmeAttemptStatus::Failed) {
                $request = $attempt->certificateRequest;

                if (
                    $request &&
                    $request->renewal_of_certificate_id &&
                    $request->status === CertificateRequestStatus::Pending
                ) {
                    $request->forceFill([
                        'status' => CertificateRequestStatus::Failed,
                        'completed_at' => now(),
                    ])->save();
                }
            }

            throw $exception;
        }
    }
}
