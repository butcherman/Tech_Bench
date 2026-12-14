<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Models\CertificateAcmeAttempt;
use App\Services\Certificates\CertificateRenewalAcmeRetryPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class CertificateRenewalAcmeRetryPolicyUnitTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_allows_an_initial_attempt_immediately(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');

        $retryAt = app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt(new Collection());

        $this->assertTrue($retryAt?->equalTo(now()));
    }

    public function test_it_applies_the_first_retry_delay_after_an_http_failure(): void
    {
        config(['certificate-management.renewal.acme_retry_delays_minutes' => [60, 240, 720]]);

        $retryAt = app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt(
            new Collection([$this->createAttempt(1, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01)]),
        );

        $this->assertTrue($retryAt?->equalTo('2026-12-14 10:00:00'));
    }

    public function test_it_increases_the_retry_delay_for_subsequent_failures(): void
    {
        config(['certificate-management.renewal.acme_retry_delays_minutes' => [60, 240, 720]]);

        $retryAt = app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt(
            new Collection([
                $this->createAttempt(1, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01, '2026-12-14 08:00:00'),
                $this->createAttempt(2, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01, '2026-12-14 09:00:00'),
            ]),
        );

        $this->assertTrue($retryAt?->equalTo('2026-12-14 13:00:00'));
    }

    public function test_it_does_not_automatically_retry_dns01_failures(): void
    {
        $retryAt = app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt(
            new Collection([$this->createAttempt(1, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Dns01)]),
        );

        $this->assertNull($retryAt);
    }

    public function test_it_does_not_retry_active_or_successful_attempts(): void
    {
        foreach ([CertificateAcmeAttemptStatus::PendingChallenge, CertificateAcmeAttemptStatus::Processing, CertificateAcmeAttemptStatus::Issued] as $status) {
            $retryAt = app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt(
                new Collection([$this->createAttempt(1, $status, CertificateAcmeChallengeType::Http01)]),
            );

            $this->assertNull($retryAt);
        }
    }

    public function test_it_stops_after_the_configured_number_of_retries(): void
    {
        config(['certificate-management.renewal.acme_retry_delays_minutes' => [60, 240, 720]]);

        $attempts = new Collection([
            $this->createAttempt(1, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01),
            $this->createAttempt(2, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01),
            $this->createAttempt(3, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01),
            $this->createAttempt(4, CertificateAcmeAttemptStatus::Failed, CertificateAcmeChallengeType::Http01),
        ]);

        $this->assertNull(app(CertificateRenewalAcmeRetryPolicy::class)->nextRetryAt($attempts));
    }

    private function createAttempt(
        int $id,
        CertificateAcmeAttemptStatus $status,
        CertificateAcmeChallengeType $challengeType,
        string $failedAt = '2026-12-14 09:00:00',
    ): CertificateAcmeAttempt {
        return new CertificateAcmeAttempt([
            'attempt_id' => $id,
            'status' => $status,
            'challenge_type' => $challengeType,
            'completed_at' => $status === CertificateAcmeAttemptStatus::Failed ? Carbon::parse($failedAt) : null,
            'created_at' => Carbon::parse($failedAt),
            'updated_at' => Carbon::parse($failedAt),
        ]);
    }
}
