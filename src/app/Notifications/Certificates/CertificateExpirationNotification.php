<?php

namespace App\Notifications\Certificates;

use App\Models\Certificate;
use App\Models\CertificateEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CertificateExpirationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Certificate $certificate,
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
        $expired = $this->event->event_type === 'certificate.expired';
        $daysRemaining = $this->event->metadata['days_remaining'] ?? null;
        $expiresAt = $this->certificate->expires_at?->toDayDateTimeString();

        $mail = (new MailMessage)
            ->subject($expired
                ? 'SSL certificate expired: '.$this->certificate->common_name
                : "SSL certificate expires in {$daysRemaining} days: ".$this->certificate->common_name)
            ->greeting('Certificate maintenance alert')
            ->line($expired
                ? 'The active SSL certificate has expired.'
                : "The active SSL certificate will expire in {$daysRemaining} days.")
            ->line('Certificate: '.$this->certificate->common_name)
            ->line('Expiration date: '.($expiresAt ?? 'Unknown'))
            ->line('Managed profile: '.$this->certificate->profile?->name);

        if (! $expired && $daysRemaining !== null) {
            $mail->line('Days remaining: '.$daysRemaining);
        }

        return $mail->line('Please review certificate management in Tech Bench.');
    }
}
