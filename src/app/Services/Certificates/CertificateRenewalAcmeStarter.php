<?php

namespace App\\Services\\Certificates;

use App\\Enums\\CertificateAcmeAttemptStatus;
use App\\Enums\\CertificateAcmeChallengeType;
use App\\Enums\\CertificateRequestStatus;
use App\\Models\\CertificateAcmeAttempt;
use App\\Models\\CertificateProfile;
use App\\Models\\CertificateRequest;
use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Log;
use Throwable;

class CertificateRenewalAcmeStarter
{
    private const REQUEST_LOCK_SECONDS = 300;

    public function __construct(
        private readonly AcmeOrderService $orders,
        private readonly AcmeChallengeService $challenges,
        private readonly CertificateRenewalAcmeRetryPolicy $retryPolicy,
        private readonly CertificateRenewalFailureNotifier $failureNotifier,
    ) {}

    /**
     * Start ACME orders for eligible renewal requests.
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
                    $lock = Cache::lock(
                        'certificate-renewal-acme-start:'.$request->request_id,
                        self::REQUEST_LOCK_SECONDS,
                    );

                    if (! $lock->get()) {
                        $results['skipped']++;

                        continue;
                    }

                    try {
                        $this->startRequest($request, $results);
                    } finally {
                        $lock->release();
                    }
                }
            }, 'request_id');

        return $results;
    }

    /**
     * @param  array{started: int, skipped: int, failed: int}  $results
     */
    private function startRequest(CertificateRequest $request, array &$results): void
    {
        // Recheck request eligibility after acquiring the distributed lock.
        $request->refresh();

        if ($request->status !== CertificateRequestStatus::Pending || $request->renewal_of_certificate_id === null) {
            $results['skipped']++;

            return;
        }

        $attempts = CertificateAcmeAttempt::query()
            ->where('request_id', $request->request_id)
            ->orderBy('attempt_id')
            ->get();

        $retryAt = $this->retryPolicy->nextRetryAt($attempts);

        if (! $retryAt || $retryAt->isFuture()) {
            $results['skipped']++;

            return;
        }

        $challengeType = $this->challengeType($request);
        $retryNumber = $attempts->count();
        $attempt = null;

        try {
            $attempt = $this->orders->create($request, $challengeType);
            $this->challenges->prepare($attempt);

            $request->profile->events()->create([
                'request_id' => $request->request_id,
                'certificate_id' => $request->renewal_of_certificate_id,
                'event_type' => $retryNumber > 0
                    ? 'certificate.renewal_acme_retry_started'
                    : 'certificate.renewal_acme_started',
                'status' => 'pending',
                'message' => $retryNumber > 0
                    ? 'A scheduled retry created a new ACME renewal order.'
                    : 'An ACME renewal order was created and its challenges were prepared.',
                'metadata' => [
                    'attempt_id' => $attempt->attempt_id,
                    'attempt_number' => $retryNumber + 1,
                    'challenge_type' => $challengeType->value,
                    'customer_action_required' => $challengeType === CertificateAcmeChallengeType::Dns01,
                ],
            ]);

            $results['started']++;
        } catch (Throwable $exception) {
            if ($attempt && $attempt->fresh()->status !== CertificateAcmeAttemptStatus::Failed) {
                $attempt->forceFill([
                    'status' => CertificateAcmeAttemptStatus::Failed,
                    'failure_code' => 'challenge_preparation_failed',
                    'failure_message' => $exception->getMessage(),
                    'completed_at' => now(),
                ])->save();
            }

            Log::warning('Unable to start ACME certificate renewal.', [
                'request_id' => $request->request_id,
                'attempt_id' => $attempt?->attempt_id,
                'exception' => $exception,
            ]);

            $request->profile->events()->create([
                'request_id' => $request->request_id,
                'certificate_id' => $request->renewal_of_certificate_id,
                'event_type' => 'certificate.renewal_acme_start_failed',
                'status' => 'failed',
                'message' => 'The ACME renewal order could not be started.',
                'metadata' => [
                    'attempt_id' => $attempt?->attempt_id,
                    'attempt_number' => $retryNumber + 1,
                    'challenge_type' => $challengeType->value,
                    'failure_message' => $exception->getMessage(),
                ],
            ]);

            $this->failureNotifier->notifyIfExhausted($request);
            $results['failed']++;
        }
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
