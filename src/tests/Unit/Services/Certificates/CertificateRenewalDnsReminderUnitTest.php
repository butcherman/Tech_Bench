<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\CertificateRenewalDnsReminder;
use App\Services\Certificates\CertificateRenewalDnsReminderNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class CertificateRenewalDnsReminderUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.renewal.dns_reminder_initial_delay_hours' => 24,
            'certificate-management.renewal.dns_reminder_interval_days' => 7,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_sends_the_first_reminder_after_one_day_and_repeats_weekly(): void
    {
        $now = Carbon::parse('2026-12-15 10:00:00');
        Carbon::setTestNow($now);
        $attempt = $this->makePendingDnsRenewalAttempt();
        $attempt->forceFill(['created_at' => $now->copy()->subDays(2)])->save();

        $notifier = Mockery::mock(CertificateRenewalDnsReminderNotifier::class);
        $notifier->shouldReceive('notify')->twice()->andReturn(true);
        $this->app->instance(CertificateRenewalDnsReminderNotifier::class, $notifier);

        $reminders = app(CertificateRenewalDnsReminder::class);

        $this->assertSame(['reminded' => 1, 'skipped' => 0], $reminders->sendDueReminders($now));
        $this->assertSame(['reminded' => 0, 'skipped' => 1], $reminders->sendDueReminders($now));

        $this->assertDatabaseHas('certificate_events', [
            'request_id' => $attempt->request_id,
            'event_type' => 'certificate.renewal_dns_reminder_sent',
            'status' => 'warning',
        ]);

        $reminderAt = $now->copy()->addDays(6);
        $this->assertSame(
            ['reminded' => 0, 'skipped' => 1],
            $reminders->sendDueReminders($reminderAt),
        );

        $reminderAt->addDay();
        $this->assertSame(
            ['reminded' => 1, 'skipped' => 0],
            $reminders->sendDueReminders($reminderAt),
        );
    }

    public function test_it_does_not_remind_before_the_initial_delay_or_after_challenge_expiry(): void
    {
        $now = Carbon::parse('2026-12-15 10:00:00');
        Carbon::setTestNow($now);
        $attempt = $this->makePendingDnsRenewalAttempt();

        $notifier = Mockery::mock(CertificateRenewalDnsReminderNotifier::class);
        $notifier->shouldNotReceive('notify');
        $this->app->instance(CertificateRenewalDnsReminderNotifier::class, $notifier);

        $reminders = app(CertificateRenewalDnsReminder::class);

        $this->assertSame(['reminded' => 0, 'skipped' => 1], $reminders->sendDueReminders($now));

        $attempt->forceFill(['created_at' => $now->copy()->subDays(2), 'expires_at' => $now->copy()->subMinute()])->save();

        $this->assertSame(['reminded' => 0, 'skipped' => 0], $reminders->sendDueReminders($now));
        $this->assertDatabaseCount('certificate_events', 0);
    }

    private function makePendingDnsRenewalAttempt(): CertificateAcmeAttempt
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
                'renewal_enabled' => true,
            ],
        );

        $certificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Active,
            'common_name' => '*.example.test',
            'sans' => ['*.example.test'],
            'fingerprint' => 'original-certificate',
            'not_before' => now()->subDays(30),
            'expires_at' => now()->addDays(10),
            'certificate_path' => 'certificates/test/original.crt',
            'private_key_path' => 'certificates/test/original.key.enc',
        ]);

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $certificate->certificate_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => '*.example.test',
            'subject' => ['CN' => '*.example.test'],
            'sans' => ['*.example.test'],
            'csr_path' => 'certificates/test/renewal.csr',
            'private_key_path' => 'certificates/test/renewal.key.enc',
            'requested_at' => now(),
        ]);

        $account = CertificateAcmeAccount::firstOrCreate(
            ['directory_hash' => hash('sha256', 'https://acme.example.test/directory')],
            [
                'directory_url' => 'https://acme.example.test/directory',
                'contact_email' => 'admin@example.test',
                'private_key_path' => 'certificates/acme/account.key.enc',
                'status' => 'registered',
                'account_url' => 'https://acme.example.test/account/1',
            ],
        );

        return CertificateAcmeAttempt::create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => CertificateAcmeChallengeType::Dns01,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['*.example.test'],
            'challenges' => [[
                'identifier' => '*.example.test',
                'record_name' => '_acme-challenge.example.test',
                'value' => 'example-challenge-value',
                'status' => 'pending',
            ]],
            'expires_at' => now()->addDays(30),
        ]);
    }
}
