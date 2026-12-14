<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\User;
use App\Models\UserRolePermission;
use App\Notifications\Certificates\CertificateExpirationNotification;
use App\Traits\AllowTrait;
use Illuminate\Support\Facades\Notification;

class CertificateExpirationNotifier
{
    use AllowTrait;

    /**
     * Notify App Settings administrators who have email notifications enabled.
     */
    public function notify(Certificate $certificate, CertificateEvent $event): void
    {
        $recipients = $this->getUsersWithPermission('App Settings')
            ->filter(fn (User $user): bool => $user->checkUserSetting('Receive Email Notifications'));

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send(
            $recipients,
            new CertificateExpirationNotification($certificate, $event),
        );
    }
}
