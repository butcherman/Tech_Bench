<?php

namespace App\\Notifications\\Certificates;

use App\\Models\\CertificateEvent;
use App\\Models\\CertificateRequest;
use Illuminate\\Bus\\Queueable;
use Illuminate\\Contracts\\Queue\\ShouldQueue;
use Illuminate\\Notifications\\Messages\\MailMessage;
use Illuminate\\Notifications\\Notification;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Log;
use Throwable;

class CertificateRenewalFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Retry transient mail transport failures instead of inheriting Horizon's
     * application-wide single-attempt default.
     */
    public int $tries = 5;

    /**
     * Retry after one minute, five minutes, fifteen minutes, and thirty minutes.
     *
     * @var array<int, int>
     */
    public array $backoff = [60, 300, 900, 1800];

    public function __construct(
        public CertificateRequest $request,
        public CertificateEvent $event,
        public int $attemptCount,
    ) {
        $this->afterCommit();
    }

    /**
     * Record a terminal mail-delivery failure after the queue exhausts retries.
     *
     * The event remains visible for administrator investigation but is not
     * automatically re-queued forever by the renewal scheduler.
     */
    public function failed(Throwable $exception): void
    {
        // Update the row directly: the notification's event model may be stale
        // if another worker wrote the dispatch claim after it was serialized.
        DB::table('certificate_events')
            ->where('event_id', $this->event->event_id)
            ->update([
                'notification_failed_at' => now(),
                'notification_dispatching_at' => null,
            ]);

        Log::error('Certificate renewal failure notification exhausted its mail retries.', [
            'event_id' => $this->event->event_id,
            'request_id' => $this->request->request_id,
            'exception' => $exception,
        ]);
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $certificate = $this->request->renewalOf;

        return (new MailMessage)
            ->subject('Automated SSL certificate renewal failed: '.$this->request->common_name)
            ->greeting('Certificate renewal failure')
            ->line('Tech Bench was unable to renew the following SSL certificate automatically.')
            ->line('Certificate: '.$this->request->common_name)
            ->line('Current expiration date: '.($certificate?->expires_at?->toDayDateTimeString() ?? 'Unknown'))
            ->line('ACME attempts: '.$this->attemptCount)
            ->line('The automatic retry limit has been reached. The current active certificate has not been replaced.')
            ->line('Please review certificate management in Tech Bench and take corrective action.');
    }
}
