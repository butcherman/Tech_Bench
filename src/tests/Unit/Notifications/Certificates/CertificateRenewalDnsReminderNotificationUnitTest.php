<?php

namespace Tests\Unit\Notifications\Certificates;

use App\Models\Certificate;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateEvent;
use App\Models\CertificateRequest;
use App\Notifications\Certificates\CertificateRenewalDnsReminderNotification;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CertificateRenewalDnsReminderNotificationUnitTest extends TestCase
{
    public function test_it_includes_dns_records_and_makes_clear_that_the_active_certificate_is_unchanged(): void
    {
        $certificate = new Certificate([
            'common_name' => '*.example.test',
            'expires_at' => Carbon::parse('2027-01-01 12:00:00'),
        ]);
        $request = new CertificateRequest(['common_name' => '*.example.test']);
        $request->setRelation('renewalOf', $certificate);

        $attempt = new CertificateAcmeAttempt([
            'expires_at' => Carbon::parse('2026-12-20 12:00:00'),
            'challenges' => [[
                'record_name' => '_acme-challenge.example.test',
                'value' => 'example-challenge-value',
            ]],
        ]);
        $event = new CertificateEvent(['event_type' => 'certificate.renewal_dns_reminder_sent']);

        $notification = new CertificateRenewalDnsReminderNotification($request, $attempt, $event);
        $mail = $notification->toMail(new \stdClass());

        $this->assertSame('Action required: SSL certificate DNS renewal for *.example.test', $mail->subject);
        $this->assertContains('TXT record name: _acme-challenge.example.test', $mail->introLines);
        $this->assertContains('TXT record value: example-challenge-value', $mail->introLines);
        $this->assertContains('The currently installed certificate has not been replaced.', $mail->introLines);
    }
}
