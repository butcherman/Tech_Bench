<?php

namespace App\Services\Certificates;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CertificateExpirationMonitor
{
    public function __construct(private CertificateExpirationNotifier $notifier) {}

    public const WARNING_WINDOW_DAYS = 30;

    /**
     * Check active certificates and record lifecycle events once per certificate.
     *
     * @return array{warnings: int, expired: int}
     */
    public function check(?Carbon $now = null): array
    {
        $now ??= now();
        $warningDate = $now->copy()->addDays(self::WARNING_WINDOW_DAYS);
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

                        $event = $lockedCertificate->events()->firstOrCreate(
                            ['event_type' => 'certificate.expiration_warning'],
                            [
                                'profile_id' => $lockedCertificate->profile_id,
                                'status' => 'warning',
                                'message' => 'The active certificate expires within 30 days.',
                                'metadata' => [
                                    'expires_at' => $lockedCertificate->expires_at->toIso8601String(),
                                    'days_remaining' => (int) $now->diffInDays($lockedCertificate->expires_at),
                                    'warning_window_days' => self::WARNING_WINDOW_DAYS,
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
