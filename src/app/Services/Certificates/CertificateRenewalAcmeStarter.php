<?php

namespace App\\Services\\Certificates;

use App\\Enums\\CertificateAcmeChallengeType;
use App\\Enums\\CertificateRequestStatus;
use App\\Models\\CertificateAcmeAttempt;
use App\\Models\\CertificateProfile;
use App\\Models\\CertificateRequest;
use Illuminate\\Support\\Facades\\Log;
use Throwable;

class CertificateRenewalAcmeStarter
{
    public function __construct(
        private readonly AcmeOrderService $orders,
        private readonly AcmeChallengeService $challenges,
    ) {}

    /**
     * Start ACME orders for pending renewal requests without an existing attempt.
     *
     * @return array{started: int, skipped: int, failed: int}
     */
    public function start(): array
    {
        $results = ['started' => 0, 'skipped' => 0, 'failed' => 0];

        if (! config('certificate-management.acme.enabled')) {
            return ['started' => 0, 'skipped' => CertificateRequest::query()
                ->whereNotNull('renewal_of_certificate_id')
                ->where('status', CertificateRequestStatus::Pending)
                ->count(), 'failed' => 0];
        }

        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->first();

        if (! $profile) {
            return $results;
        }

        $profile->requests()
            ->whereNotNull('renewal_of_certificate_id')
            ->where('status', CertificateRequestStatus::Pending)
            ->orderBy('request_id')
            ->chunkById(100, function ($requests) use (&$results): void {
                foreach ($requests as $request) {
                    if (CertificateAcmeAttempt::query()->where('request_id', $request->request_id)->exists()) {
                        $results['skipped']++;

                        continue;
                    }

                    $challengeType = $this->challengeType($request);

                    try {
                        $attempt = $this->orders->create($request, $challengeType);
                        $this->challenges->prepare($attempt);

                        $request->profile->events()->create([
                            'request_id' => $request->request_id,
                            'certificate_id' => $request->renewal_of_certificate_id,
                            'event_type' => 'certificate.renewal_acme_started',
                            'status' => 'pending',
                            'message' => 'An ACME renewal order was created and its challenges were prepared.',
                            'metadata' => [
                                'attempt_id' => $attempt->attempt_id,
                                'challenge_type' => $challengeType->value,
                                'customer_action_required' => $challengeType === CertificateAcmeChallengeType::Dns01,
                            ],
                        ]);

                        $results['started']++;
                    } catch (Throwable $exception) {
                        Log::warning('Unable to start ACME certificate renewal.', [
                            'request_id' => $request->request_id,
                            'exception' => $exception,
                        ]);

                        $request->profile->events()->create([
                            'request_id' => $request->request_id,
                            'certificate_id' => $request->renewal_of_certificate_id,
                            'event_type' => 'certificate.renewal_acme_start_failed',
                            'status' => 'failed',
                            'message' => 'The ACME renewal order could not be started.',
                            'metadata' => [
                                'challenge_type' => $challengeType->value,
                                'failure_message' => $exception->getMessage(),
                            ],
                        ]);

                        $results['failed']++;
                    }
                }
            }, 'request_id');

        return $results;
    }

    private function challengeType(CertificateRequest $request): CertificateAcmeChallengeType
    {
        $names = array_merge([$request->common_name], $request->sans ?? []);

        return collect($names)->contains(
            fn (mixed $name): bool => is_string($name) && str_starts_with(strtolower($name), '*.')
        )
            ? CertificateAcmeChallengeType::Dns01
            : CertificateAcmeChallengeType::Http01;
    }
}
