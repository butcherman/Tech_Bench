<?php

namespace App\Contracts;

use App\Models\User;
use Inertia\Response;

interface TwoFactorMethodHandlerContract
{
    /**
     * Determine if the selected method is enabled & available
     */
    public function enabled(): bool;

    /**
     * Setup The MFA Method
     */
    public function setup(): Response;

    /**
     * Finish the setup process by verifying MFA
     */
    public function verify(): bool;

    /**
     * Generate the MFA Challenge for login
     */
    public function sendChallenge(User $user): void;

    /**
     * Verify and validate the MFA Challenge
     */
    public function verifyChallenge(): bool;
}
