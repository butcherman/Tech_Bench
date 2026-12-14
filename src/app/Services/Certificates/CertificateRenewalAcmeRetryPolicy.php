<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Models\CertificateAcmeAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class CertificateRenewalAcmeRetryPolicy
{
    /**
     * Return the next eligible retry time for an attempt history.
     *
     * The configured delay list represents retries after the initial attempt.
     * For example, three delays permit one initial attempt and three retries.
     *
     * @param  Collection<int, CertificateAcmeAttempt>  $attempts
     */
    public function nextRetryAt(Collection $attempts): ?Carbon
    {
        if ($attempts->isEmpty()) {
            return now();
        }

        $latest = $attempts->sortBy('attempt_id')->last();

        if (
            ! $latest ||
            $latest->status !== CertificateAcmeAttemptStatus::Failed ||
            $latest->challenge_type !== CertificateAcmeChallengeType::Http01
        ) {
            return null;
        }

        $delays = array_values(array_filter(
            config('certificate-management.renewal.acme_retry_delays_minutes', [60, 240, 720]),
            fn (mixed $delay): bool => is_numeric($delay) && (int) $delay > 0,
        ));

        $attemptCount = $attempts->count();

        if ($attemptCount > count($delays)) {
            return null;
        }

        $failedAt = $latest->completed_at
            ?? $latest->updated_at
            ?? $latest->created_at;

        if (! $failedAt) {
            return null;
        }

        return Carbon::parse($failedAt)->addMinutes((int) $delays[$attemptCount - 1]);
    }
}
