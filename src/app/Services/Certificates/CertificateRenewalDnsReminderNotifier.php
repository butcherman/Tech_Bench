<?php

namespace App\Services\Certificates;

use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateEvent;
use App\Models\CertificateRequest;
use App\Models\User;
use App\Notifications\Certificates\CertificateRenewalDnsReminderNotification;
use App\Traits\AllowTrait;
use Illuminate\Support\Facades\Notification;

class CertificateRenewalDnsReminderNotifier
{
    use AllowTrait;

    /**
     * Send a reminder to administrators who can manage App Settings.
     */
    public function notify(
        CertificateRequest $request,
        CertificateAcmeAttempt $attempt,
        CertificateEvent $event,
    ): bool {
        $recipients = $this->getUsersWithPermission('App Settings')
            ->filter(fn (User $user): bool => $user->checkUserSetting('Receive Email Notifications'));

        if ($recipients->isEmpty()) {
            return false;
        }

        Notification::send(
            $recipients,
            new CertificateRenewalDnsReminderNotification($request, $attempt, $event),
        );

        return true;
    }
}
