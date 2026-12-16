<?php

namespace App\Notifications\Certificates;

use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateEvent;
use App\Models\CertificateRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CertificateRenewalDnsReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public CertificateRequest $request,
        public CertificateAcmeAttempt $attempt,
        public CertificateEvent $event,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $certificate = $this->request->renewalOf;
        $mail = (new MailMessage)
            ->subject('Action required: SSL certificate DNS renewal for '.$this->request->common_name)
            ->greeting('SSL certificate renewal requires DNS validation')
            ->line('Tech Bench is waiting for manual DNS-01 validation to renew this certificate.')
            ->line('Certificate: '.$this->request->common_name)
            ->line('Current certificate expiration: '.($certificate?->expires_at?->toDayDateTimeString() ?? 'Unknown'))
            ->line('ACME challenge expiration: '.($this->attempt->expires_at?->toDayDateTimeString() ?? 'Unknown'))
            ->line('Publish each TXT record below, then open Maintenance → SSL Certificates in Tech Bench and click Verify DNS.');

        foreach ($this->attempt->challenges ?? [] as $challenge) {
            if (! is_array($challenge)) {
                continue;
            }

            $recordName = $challenge['record_name'] ?? null;
            $value = $challenge['value'] ?? null;

            if (is_string($recordName) && is_string($value)) {
                $mail->line('TXT record name: '.$recordName)
                    ->line('TXT record value: '.$value);
            }
        }

        return $mail
            ->line('If DNS verification fails or the ACME challenge expires, correct the DNS record and start a new renewal request.')
            ->line('The currently installed certificate has not been replaced.');
    }
}
