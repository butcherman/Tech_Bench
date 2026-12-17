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
        $attempts = CertificateAcmeAttempt::query()
            ->where('request_id', $request->request_id)
            ->orderBy('attempt_id')
            ->get();

        $latest = $attempts->last();

        if (
            ! $latest ||
            $latest->status !== CertificateAcmeAttemptStatus::Failed ||
            $latest->challenge_type !== CertificateAcmeChallengeType::Http01 ||
            $this->retryPolicy->nextRetryAt($attempts) !== null
        ) {
            return false;
        }

        $alreadyNotified = $request->events()
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->exists();

        if ($alreadyNotified) {
            return false;
        }

        /** @var CertificateEvent $event */
        $event = $request->profile->events()->create([
            'certificate_id' => $request->renewal_of_certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_retries_exhausted',
            'status' => 'failed',
            'message' => 'Automated HTTP-01 certificate renewal failed after all configured attempts.',
            'metadata' => [
                'attempt_count' => $attempts->count(),
                'last_attempt_id' => $latest->attempt_id,
                'failure_code' => $latest->failure_code,
            ],
        ]);

        // Close the renewal request so the planner can create a fresh request
        // on its next run. The currently active certificate is not modified.
        $request->forceFill([
            'status' => CertificateRequestStatus::Failed,
            'completed_at' => now(),
        ])->save();

        $recipients = $this->getUsersWithPermission('App Settings')
            ->filter(fn (User $user): bool => $user->checkUserSetting('Receive Email Notifications'));

        if ($recipients->isNotEmpty()) {
            Notification::send(
                $recipients,
                new CertificateRenewalFailedNotification(
                    $request->loadMissing('renewalOf', 'profile'),
                    $event,
                    $attempts->count(),
                ),
            );
        }

        return true;
    }
}
