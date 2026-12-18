<?php

namespace Tests\Unit\Notifications\Certificates;

use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Notifications\Certificates\CertificateRenewalFailedNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CertificateRenewalFailedNotificationUnitTest extends TestCase
{
    public function test_it_uses_a_bounded_retry_policy_for_transient_mail_failures(): void
    {
        $request = new CertificateRequest(['common_name' => 'portal.example.test']);
        $event = new CertificateEvent([
            'event_type' => 'certificate.renewal_acme_retries_exhausted',
        ]);

        $notification = new CertificateRenewalFailedNotification($request, $event, 4);

        $this->assertSame(5, $notification->tries);
        $this->assertSame([60, 300, 900, 1800], $notification->backoff);
    }

    public function test_it_passes_the_retry_policy_to_the_queued_notification_job(): void
    {
        Queue::fake();

        $notifiable = new class
        {
            use Notifiable;
        };

        Notification::send(
            $notifiable,
            new CertificateRenewalFailedNotification(
                new CertificateRequest(['common_name' => 'portal.example.test']),
                new CertificateEvent(['event_type' => 'certificate.renewal_acme_retries_exhausted']),
                4,
            ),
        );

        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job): bool {
            return $job->tries === 5
                && $job->backoff() === [60, 300, 900, 1800];
        });
    }

    public function test_it_includes_renewal_failure_details_without_claiming_the_active_certificate_was_replaced(): void
    {
        $certificate = new Certificate([
            'common_name' => 'portal.example.test',
            'expires_at' => Carbon::parse('2027-01-01 12:00:00'),
        ]);
        $request = new CertificateRequest(['common_name' => 'portal.example.test']);
        $request->setRelation('renewalOf', $certificate);
        $request->setRelation('profile', new CertificateProfile(['name' => 'Tech Bench Web']));

        $event = new CertificateEvent([
            'event_type' => 'certificate.renewal_acme_retries_exhausted',
        ]);

        $notification = new CertificateRenewalFailedNotification($request, $event, 4);
        $mail = $notification->toMail(new \stdClass());

        $this->assertSame('Automated SSL certificate renewal failed: portal.example.test', $mail->subject);
        $this->assertContains('ACME attempts: 4', $mail->introLines);
        $this->assertContains('The automatic retry limit has been reached. The current active certificate has not been replaced.', $mail->introLines);
    }
}
