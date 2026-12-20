<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateExpirationMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CertificateExpirationMonitorUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_records_a_single_warning_when_an_active_certificate_enters_the_30_day_window(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);

        $certificate = $this->makeCertificate(CertificateStatus::Active, $now->copy()->addDays(20));

        $monitor = app(CertificateExpirationMonitor::class);

        $this->assertSame(['warnings' => 1, 'expired' => 0], $monitor->check());
        $this->assertSame(['warnings' => 0, 'expired' => 0], $monitor->check());

        $this->assertDatabaseCount('certificate_events', 1);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.expiration_warning',
            'status' => 'warning',
        ]);
    }

    public function test_it_records_distinct_14_day_and_7_day_reminders_once_each(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);

        $certificate = $this->makeCertificate(CertificateStatus::Active, $now->copy()->addDays(20));
        $monitor = app(CertificateExpirationMonitor::class);

        $this->assertSame(['warnings' => 1, 'expired' => 0], $monitor->check());

        Carbon::setTestNow($now->copy()->addDays(7));
        $this->assertSame(['warnings' => 1, 'expired' => 0], $monitor->check());
        $this->assertSame(['warnings' => 0, 'expired' => 0], $monitor->check());

        Carbon::setTestNow($now->copy()->addDays(13));
        $this->assertSame(['warnings' => 1, 'expired' => 0], $monitor->check());
        $this->assertSame(['warnings' => 0, 'expired' => 0], $monitor->check());

        $this->assertDatabaseCount('certificate_events', 3);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.expiration_warning',
            'status' => 'warning',
        ]);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.expiration_warning_14_days',
            'status' => 'warning',
        ]);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.expiration_warning_7_days',
            'status' => 'warning',
        ]);
    }

    public function test_it_marks_an_expired_active_certificate_and_records_one_expiration_event(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);

        $certificate = $this->makeCertificate(CertificateStatus::Active, $now->copy()->subMinute());

        $monitor = app(CertificateExpirationMonitor::class);

        $this->assertSame(['warnings' => 0, 'expired' => 1], $monitor->check());
        $this->assertSame(['warnings' => 0, 'expired' => 0], $monitor->check());

        $this->assertSame(CertificateStatus::Expired, $certificate->fresh()->status);
        $this->assertDatabaseCount('certificate_events', 1);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.expired',
            'status' => 'expired',
        ]);
    }

    public function test_it_ignores_active_certificates_outside_the_warning_window(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);

        $certificate = $this->makeCertificate(CertificateStatus::Active, $now->copy()->addDays(31));

        $results = app(CertificateExpirationMonitor::class)->check();

        $this->assertSame(['warnings' => 0, 'expired' => 0], $results);
        $this->assertSame(CertificateStatus::Active, $certificate->fresh()->status);
        $this->assertDatabaseCount('certificate_events', 0);
    }

    public function test_it_ignores_certificates_that_are_not_active(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);

        $certificate = $this->makeCertificate(CertificateStatus::Valid, $now->copy()->addDays(5));

        $results = app(CertificateExpirationMonitor::class)->check();

        $this->assertSame(['warnings' => 0, 'expired' => 0], $results);
        $this->assertSame(CertificateStatus::Valid, $certificate->fresh()->status);
        $this->assertDatabaseCount('certificate_events', 0);
    }

    private function makeCertificate(CertificateStatus $status, Carbon $expiresAt): Certificate
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );

        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => $status,
            'common_name' => 'portal.example.test',
            'sans' => ['portal.example.test'],
            'fingerprint' => 'fingerprint-'.uniqid(),
            'not_before' => now()->subDay(),
            'expires_at' => $expiresAt,
            'certificate_path' => 'certificates/test/certificate.crt',
            'chain_path' => 'certificates/test/chain.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);
    }
}
