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
use App\Models\CertificateEvent;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Models\User;
use App\Notifications\Certificates\CertificateRenewalFailedNotification;
use App\Services\Certificates\CertificateRenewalFailureNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CertificateRenewalFailureNotifierUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['certificate-management.renewal.acme_retry_delays_minutes' => [60, 240, 720]]);
    }

    public function test_it_records_one_terminal_event_after_all_http01_retries_are_exhausted(): void
    {
        Notification::fake();
        $admin = User::findOrFail(1);
        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        $notifier = app(CertificateRenewalFailureNotifier::class);

        $this->assertTrue($notifier->notifyIfExhausted($request));
        $this->assertFalse($notifier->notifyIfExhausted($request));
        $this->assertCount(1, Notification::sent($admin, CertificateRenewalFailedNotification::class));

        $this->assertDatabaseCount('certificate_events', 1);
        $this->assertSame(CertificateRequestStatus::Failed, $request->fresh()->status);
        $this->assertNotNull($request->fresh()->completed_at);
        $this->assertDatabaseMissing('certificate_events', [
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_retries_exhausted',
            'notification_dispatched_at' => null,
        ]);
        $this->assertNotNull(CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->value('notification_dispatched_at'));

        // The test environment has an eligible administrator, so the first
        // notification dispatch is recorded and there is nothing left to retry.
        $this->assertSame(0, $notifier->dispatchPendingNotifications());
        $this->assertCount(1, Notification::sent($admin, CertificateRenewalFailedNotification::class));
    }

    public function test_it_retries_a_pending_failure_notification_after_email_notifications_are_enabled(): void
    {
        Notification::fake();
        $admin = User::findOrFail(1);
        $admin->UserSettings()->where('setting_type_id', 1)->update(['value' => false]);
        $admin->unsetRelation('UserSettings');

        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        $notifier = app(CertificateRenewalFailureNotifier::class);

        $this->assertTrue($notifier->notifyIfExhausted($request));
        $event = CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->firstOrFail();

        $this->assertNull($event->notification_dispatched_at);
        $this->assertCount(0, Notification::sent($admin, CertificateRenewalFailedNotification::class));

        $admin->UserSettings()->where('setting_type_id', 1)->update(['value' => true]);
        $admin->unsetRelation('UserSettings');

        $this->assertSame(1, $notifier->dispatchPendingNotifications());
        $this->assertNotNull($event->fresh()->notification_dispatched_at);
        $this->assertCount(1, Notification::sent($admin, CertificateRenewalFailedNotification::class));

        $this->assertSame(0, $notifier->dispatchPendingNotifications());
        $this->assertCount(1, Notification::sent($admin, CertificateRenewalFailedNotification::class));
    }

    public function test_it_prevents_duplicate_dispatch_while_another_worker_holds_a_live_claim(): void
    {
        Notification::fake();
        $admin = User::findOrFail(1);
        $admin->UserSettings()->where('setting_type_id', 1)->update(['value' => false]);
        $admin->unsetRelation('UserSettings');

        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        $notifier = app(CertificateRenewalFailureNotifier::class);
        $this->assertTrue($notifier->notifyIfExhausted($request));

        $event = CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->firstOrFail();

        $admin->UserSettings()->where('setting_type_id', 1)->update(['value' => true]);
        $admin->unsetRelation('UserSettings');

        DB::table('certificate_events')
            ->where('event_id', $event->event_id)
            ->update(['notification_dispatching_at' => now()]);

        $this->assertSame(0, $notifier->dispatchPendingNotifications());
        $this->assertCount(0, Notification::sent($admin, CertificateRenewalFailedNotification::class));

        DB::table('certificate_events')
            ->where('event_id', $event->event_id)
            ->update(['notification_dispatching_at' => now()->subMinutes(11)]);

        $this->assertSame(1, $notifier->dispatchPendingNotifications());
        $this->assertCount(1, Notification::sent($admin, CertificateRenewalFailedNotification::class));
        $this->assertNotNull($event->fresh()->notification_dispatched_at);
        $this->assertNull($event->fresh()->notification_dispatching_at);
    }

    public function test_it_leaves_failure_notifications_pending_when_queue_dispatch_throws(): void
    {
        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        Notification::shouldReceive('send')
            ->twice()
            ->andThrow(new \RuntimeException('Queue is temporarily unavailable.'));

        $notifier = app(CertificateRenewalFailureNotifier::class);

        $this->assertTrue($notifier->notifyIfExhausted($request));

        $event = CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->firstOrFail();

        $this->assertNull($event->notification_dispatched_at);
        $this->assertNull($event->notification_dispatching_at);
        $this->assertSame(0, $notifier->dispatchPendingNotifications());
        $this->assertNull($event->fresh()->notification_dispatched_at);
        $this->assertNull($event->fresh()->notification_dispatching_at);
        $this->assertSame(CertificateRequestStatus::Failed, $request->fresh()->status);
    }

    public function test_it_records_a_terminal_mail_failure_and_does_not_requeue_it_forever(): void
    {
        Notification::fake();
        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        $notifier = app(CertificateRenewalFailureNotifier::class);
        $this->assertTrue($notifier->notifyIfExhausted($request));

        $event = CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate.renewal_acme_retries_exhausted')
            ->firstOrFail();

        DB::table('certificate_events')
            ->where('event_id', $event->event_id)
            ->update(['notification_dispatching_at' => now()]);

        $notification = new CertificateRenewalFailedNotification($request, $event, 4);
        $job = new SendQueuedNotifications([], $notification, ['mail']);
        $job->failed(new \RuntimeException('Mail transport permanently unavailable.'));

        $this->assertNotNull($event->fresh()->notification_failed_at);
        $this->assertNull($event->fresh()->notification_dispatching_at);
        $this->assertSame(0, $notifier->dispatchPendingNotifications());
        $this->assertNotNull($event->fresh()->notification_dispatched_at);
    }

    public function test_it_does_not_record_terminal_failure_before_the_retry_limit(): void
    {
        $request = $this->makeRenewalRequest();

        foreach (range(1, 3) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Http01);
        }

        $this->assertFalse(app(CertificateRenewalFailureNotifier::class)->notifyIfExhausted($request));
        $this->assertDatabaseCount('certificate_events', 0);
    }

    public function test_it_does_not_send_automated_failure_notifications_for_dns01_attempts(): void
    {
        $request = $this->makeRenewalRequest();

        foreach (range(1, 4) as $number) {
            $this->makeAttempt($request, CertificateAcmeChallengeType::Dns01);
        }

        $this->assertFalse(app(CertificateRenewalFailureNotifier::class)->notifyIfExhausted($request));
        $this->assertDatabaseCount('certificate_events', 0);
    }

    private function makeRenewalRequest(): CertificateRequest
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
            'common_name' => 'portal.example.test',
            'sans' => ['portal.example.test'],
            'fingerprint' => 'original-certificate',
            'not_before' => now()->subDays(30),
            'expires_at' => now()->addDays(10),
            'certificate_path' => 'certificates/test/original.crt',
            'private_key_path' => 'certificates/test/original.key.enc',
        ]);

        return CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $certificate->certificate_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificates/test/renewal.csr',
            'private_key_path' => 'certificates/test/renewal.key.enc',
            'requested_at' => now(),
        ]);
    }

    private function makeAttempt(
        CertificateRequest $request,
        CertificateAcmeChallengeType $challengeType,
    ): CertificateAcmeAttempt {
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
            'profile_id' => $request->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $challengeType,
            'status' => CertificateAcmeAttemptStatus::Failed,
            'identifiers' => ['portal.example.test'],
            'failure_code' => 'test_failure',
            'failure_message' => 'Test failure',
            'completed_at' => now(),
        ]);
    }
}
