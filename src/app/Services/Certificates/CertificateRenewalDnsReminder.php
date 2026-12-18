<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CertificateRenewalDnsReminder
{
    public function __construct(
        private readonly CertificateRenewalDnsReminderNotifier $notifier,
    ) {}

    /**
     * Send due reminders for pending manual DNS-01 renewal challenges.
     *
     * @return array{reminded: int, skipped: int}
     */
    public function sendDueReminders(?Carbon $now = null): array
    {
        $now ??= now();
        $results = ['reminded' => 0, 'skipped' => 0];

        CertificateAcmeAttempt::query()
            ->where('challenge_type', CertificateAcmeChallengeType::Dns01)
            ->where('status', CertificateAcmeAttemptStatus::PendingChallenge)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->whereHas('certificateRequest', fn ($query) => $query
                ->whereNotNull('renewal_of_certificate_id')
                ->where('status', CertificateRequestStatus::Pending))
            ->orderBy('attempt_id')
            ->chunkById(50, function ($attempts) use ($now, &$results): void {
                foreach ($attempts as $candidate) {
                    $sent = DB::transaction(function () use ($candidate, $now): bool {
                        $attempt = CertificateAcmeAttempt::query()
                            ->with(['certificateRequest.renewalOf', 'profile'])
                            ->whereKey($candidate->attempt_id)
                            ->lockForUpdate()
                            ->first();

                        $request = $attempt?->certificateRequest;

                        if (
                            ! $attempt ||
                            ! $request ||
                            ! $request->renewal_of_certificate_id ||
                            $request->status !== CertificateRequestStatus::Pending ||
                            $attempt->status !== CertificateAcmeAttemptStatus::PendingChallenge ||
                            $attempt->challenge_type !== CertificateAcmeChallengeType::Dns01 ||
                            ! $attempt->expires_at ||
                            $attempt->expires_at->lte($now)
                        ) {
                            return false;
                        }

                        $lastReminder = $attempt->profile->events()
                            ->where('request_id', $request->request_id)
                            ->where('event_type', 'certificate.renewal_dns_reminder_sent')
                            ->orderByDesc('created_at')
                            ->orderByDesc('event_id')
                            ->first();

                        $initialDelayHours = max(1, (int) config(
                            'certificate-management.renewal.dns_reminder_initial_delay_hours',
                            24,
                        ));
                        $intervalDays = max(1, (int) config(
                            'certificate-management.renewal.dns_reminder_interval_days',
                            7,
                        ));
                        $dueAt = $lastReminder
                            ? $lastReminder->created_at?->copy()->addDays($intervalDays)
                            : $attempt->created_at?->copy()->addHours($initialDelayHours);

                        if (! $dueAt || $now->lt($dueAt)) {
                            return false;
                        }

                        $reminderNumber = (int) ($lastReminder?->metadata['reminder_number'] ?? 0) + 1;
                        $event = $attempt->profile->events()->create([
                            'certificate_id' => $request->renewal_of_certificate_id,
                            'request_id' => $request->request_id,
                            'event_type' => 'certificate.renewal_dns_reminder_sent',
                            'status' => 'warning',
                            'message' => 'An administrator reminder was sent for the pending DNS-01 certificate renewal.',
                            'metadata' => [
                                'attempt_id' => $attempt->attempt_id,
                                'reminder_number' => $reminderNumber,
                                'challenge_expires_at' => $attempt->expires_at->toIso8601String(),
                            ],
                            'created_at' => $now,
                        ]);

                        if (! $this->notifier->notify($request, $attempt, $event)) {
                            $event->delete();

                            return false;
                        }

                        return true;
                    });

                    $results[$sent ? 'reminded' : 'skipped']++;
                }
            }, 'attempt_id');

        return $results;
    }
}
