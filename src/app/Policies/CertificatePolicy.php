<?php

namespace App\Policies;

use App\Models\Certificate;
use App\Models\User;
use App\Traits\AllowTrait;

class CertificatePolicy
{
    use AllowTrait;

    /**
     * Determine whether the user can deploy a validated certificate.
     */
    public function deploy(User $user, Certificate $certificate): bool
    {
        return $this->checkPermission($user, 'Manage Certificates');
    }
}
