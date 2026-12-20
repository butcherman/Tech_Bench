<?php

namespace App\Services\Certificates;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CertificateExpirationMonitor
{
    public function __construct(private CertificateExpirationNotifier $notifier) {}

    public const WARNING_WINDOWS_DAYS = [30, 14, 7];

    /**
     * Check active certificates and record each expiration reminder once.
     *
     * @return array{warnings: int, expired: int}
     */
    public function check(?Carbon $now = null): array
    {
        $now ??= now();
        $warningDate = $now->copy()->addDays(self::WARNING_WINDOWS_DAYS[0]);
        $results = ['warnings' => 0, 'expired' => 0];

        Certificate::query()
            ->where('status', CertificateStatus::Active)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $warningDate)
            ->orderBy('certificate_id')
            ->chunkById(100, function ($certificates) use ($now, &$results): void {
                foreach ($certificates as $certificate) {
                    DB::transaction(function () use ($certificate, $now, &$results): void {
                        $lockedCertificate = Certificate::query()
                            ->whereKey($certificate->getKey())
                            ->lockForUpdate()
                            ->first();

                        if (! $lockedCertificate || $lockedCertificate->status !== CertificateStatus::Active) {
                            return;
                        }

                        if ($lockedCertificate->expires_at->lte($now)) {
                            $event = $lockedCertificate->events()->firstOrCreate(
                                ['event_type' => 'certificate.expired'],
                                [
                                    'profile_id' => $lockedCertificate->profile_id,
                                    'status' => 'expired',
                                    'message' => 'The active certificate has expired.',
                                    'metadata' => [
                                        'expires_at' => $lockedCertificate->expires_at->toIso8601String(),
                                    ],
                                ],
                            );

                            $lockedCertificate->update(['status' => CertificateStatus::Expired]);

                            if ($event->wasRecentlyCreated) {
                                $this->notifier->notify($lockedCertificate, $event);
                                $results['expired']++;
                            }

                            return;
                        }

                        $daysRemaining = (int) $now->diffInDays($lockedCertificate->expires_at);
                        $warningWindowDays = collect(self::WARNING_WINDOWS_DAYS)
                            ->sort()
                            ->first(fn (int $days): bool => $daysRemaining <= $days);

                        if ($warningWindowDays === null) {
                            return;
                        }

                        $eventType = $warningWindowDays === 30
                            ? 'certificate.expiration_warning'
                            : "certificate.expiration_warning_{$warningWindowDays}_days";

                        $event = $lockedCertificate->events()->firstOrCreate(
                            ['event_type' => $eventType],
                            [
                                'profile_id' => $lockedCertificate->profile_id,
                                'status' => 'warning',
                                'message' => "The active certificate expires within {$warningWindowDays} days.",
                                'metadata' => [
                                    'expires_at' => $lockedCertificate->expires_at->toIso8601String(),
                                    'days_remaining' => $daysRemaining,
                                    'warning_window_days' => $warningWindowDays,
                                ],
                            ],
                        );

                        if ($event->wasRecentlyCreated) {
                            $this->notifier->notify($lockedCertificate, $event);
                            $results['warnings']++;
                        }
                    });
                }
            }, 'certificate_id');

        return $results;
    }
}
