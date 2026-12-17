<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateEvent;
use App\Models\CertificateRequest;
use App\Models\User;
use App\Notifications\Certificates\CertificateRenewalFailedNotification;
use App\Traits\AllowTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class CertificateRenewalFailureNotifier
{
    use AllowTrait;

    public function __construct(
        private readonly CertificateRenewalAcmeRetryPolicy $retryPolicy,
    ) {}

    /**
     * Notify administrators once the bounded HTTP-01 retry sequence is exhausted.
     */
    public function notifyIfExhausted(CertificateRequest $request): bool
    {
        [$event, $attemptCount, $notificationRequest] = DB::transaction(function () use ($request): array {
            // Lock the request row so concurrent scheduler runs cannot both
            // record terminal exhaustion or dispatch duplicate notifications.
            $lockedRequest = CertificateRequest::query()
                ->lockForUpdate()
                ->find($request->request_id);

            if (! $lockedRequest) {
                return [null, 0, null];
            }

            $attempts = CertificateAcmeAttempt::query()
                ->where('request_id', $lockedRequest->request_id)
                ->orderBy('attempt_id')
                ->get();

            $latest = $attempts->last();

            if (
                ! $latest ||
                $latest->status !== CertificateAcmeAttemptStatus::Failed ||
                $latest->challenge_type !== CertificateAcmeChallengeType::Http01 ||
                $this->retryPolicy->nextRetryAt($attempts) !== null
            ) {
                return [null, 0, null];
            }

            $alreadyNotified = CertificateEvent::query()
                ->where('request_id', $lockedRequest->request_id)
                ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
                ->exists();

            if ($alreadyNotified) {
                return [null, 0, null];
            }

            /** @var CertificateEvent $event */
            $event = $lockedRequest->profile->events()->create([
                'certificate_id' => $lockedRequest->renewal_of_certificate_id,
                'request_id' => $lockedRequest->request_id,
                'event_type' => 'certificate.renewal_acme_retries_exhausted',
                'status' => 'failed',
                'message' => 'Automated HTTP-01 certificate renewal failed after all configured attempts.',
                'metadata' => [
                    'attempt_count' => $attempts->count(),
                    'last_attempt_id' => $latest->attempt_id,
                    'failure_code' => $latest->failure_code,
                ],
            ]);

            // Close the request so the planner can create a fresh one.
            $lockedRequest->forceFill([
                'status' => CertificateRequestStatus::Failed,
                'completed_at' => now(),
            ])->save();

            return [$event, $attempts->count(), $lockedRequest];
        });

        if (! $event || ! $notificationRequest) {
            return false;
        }

        $recipients = $this->getUsersWithPermission('App Settings')
            ->filter(fn (User $user): bool => $user->checkUserSetting('Receive Email Notifications'));

        if ($recipients->isNotEmpty()) {
            Notification::send(
                $recipients,
                new CertificateRenewalFailedNotification(
                    $notificationRequest->loadMissing('renewalOf', 'profile'),
                    $event,
                    $attemptCount,
                ),
            );
        }

        return true;
    }
}
