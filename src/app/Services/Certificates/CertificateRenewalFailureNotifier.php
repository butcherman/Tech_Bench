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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class CertificateRenewalFailureNotifier
{
    use AllowTrait;

    public function __construct(
        private readonly CertificateRenewalAcmeRetryPolicy $retryPolicy,
    ) {}

    /**
     * Record terminal exhaustion and attempt to dispatch its administrator notification.
     */
    public function notifyIfExhausted(CertificateRequest $request): bool
    {
        [$event, $attemptCount, $notificationRequest, $created] = DB::transaction(function () use ($request): array {
            $lockedRequest = CertificateRequest::query()
                ->lockForUpdate()
                ->find($request->request_id);

            if (! $lockedRequest) {
                return [null, 0, null, false];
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
                return [null, 0, null, false];
            }

            $created = false;

            $event = CertificateEvent::query()
                ->where('request_id', $lockedRequest->request_id)
                ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
                ->first();

            if (! $event) {
                $created = true;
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
            }

            // Close the request so the planner can create a fresh one.
            if ($lockedRequest->status !== CertificateRequestStatus::Failed) {
                $lockedRequest->forceFill([
                    'status' => CertificateRequestStatus::Failed,
                    'completed_at' => now(),
                ])->save();
            }

            return [$event, (int) ($event->metadata['attempt_count'] ?? $attempts->count()), $lockedRequest, $created];
        });

        if (! $event || ! $notificationRequest) {
            return false;
        }

        $this->dispatchNotification($event, $notificationRequest, $attemptCount);

        return $created;
    }

    /**
     * Retry terminal-failure notifications that were not successfully queued.
     *
     * The timestamp is written only after Notification::send returns. A crash
     * between queue dispatch and this update can cause a duplicate, but cannot
     * permanently suppress an alert that was never queued.
     */
    public function dispatchPendingNotifications(): int
    {
        $dispatched = 0;

        CertificateEvent::query()
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->whereNull('notification_dispatched_at')
            ->whereNull('notification_failed_at')
            ->where(function ($query): void {
                $query->whereNull('notification_dispatching_at')
                    ->orWhere('notification_dispatching_at', '<=', now()->subMinutes(10));
            })
            ->with('request.renewalOf', 'request.profile')
            ->orderBy('event_id')
            ->chunkById(50, function ($events) use (&$dispatched): void {
                foreach ($events as $event) {
                    if (! $event->request) {
                        continue;
                    }

                    $attemptCount = (int) ($event->metadata['attempt_count'] ?? 0);

                    if ($this->dispatchNotification($event, $event->request, $attemptCount)) {
                        $dispatched++;
                    }
                }
            }, 'event_id');

        return $dispatched;
    }

    private function dispatchNotification(
        CertificateEvent $event,
        CertificateRequest $request,
        int $attemptCount,
    ): bool {
        if ($event->notification_dispatched_at !== null) {
            return false;
        }

        $recipients = $this->getUsersWithPermission('App Settings')
            ->filter(fn (User $user): bool => $user->checkUserSetting('Receive Email Notifications'));

        if ($recipients->isEmpty()) {
            return false;
        }

        // Atomically claim the event so overlapping scheduler runs cannot
        // queue the same alert. A stale claim is recoverable after ten minutes.
        $claimedAt = now();
        $claimed = DB::table('certificate_events')
            ->where('event_id', $event->event_id)
            ->whereNull('notification_dispatched_at')
            ->whereNull('notification_failed_at')
            ->where(function ($query): void {
                $query->whereNull('notification_dispatching_at')
                    ->orWhere('notification_dispatching_at', '<=', now()->subMinutes(10));
            })
            ->update(['notification_dispatching_at' => $claimedAt]);

        if ($claimed !== 1) {
            return false;
        }

        try {
            Notification::send(
                $recipients,
                new CertificateRenewalFailedNotification(
                    $request->loadMissing('renewalOf', 'profile'),
                    $event,
                    $attemptCount,
                ),
            );

            DB::table('certificate_events')
                ->where('event_id', $event->event_id)
                ->where('notification_dispatching_at', $claimedAt)
                ->update([
                    'notification_dispatched_at' => now(),
                    'notification_dispatching_at' => null,
                ]);

            return true;
        } catch (Throwable $exception) {
            // Release only this dispatcher's claim; another worker may have
            // recovered an expired claim while this worker was still running.
            DB::table('certificate_events')
                ->where('event_id', $event->event_id)
                ->where('notification_dispatching_at', $claimedAt)
                ->update(['notification_dispatching_at' => null]);

            Log::warning('Unable to dispatch certificate renewal failure notification; it will be retried.', [
                'event_id' => $event->event_id,
                'request_id' => $request->request_id,
                'exception' => $exception,
            ]);

            return false;
        }
    }
}
