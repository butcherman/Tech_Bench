<?php

namespace App\Contracts;

use App\Http\Requests\Auth\TwoFactorLoginRequest;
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
    public function setup(User $user): Response;

    /**
     * Finish the setup process by verifying MFA
     */
    public function confirmSetup(User $user, TwoFactorLoginRequest $request): mixed;

    /**
     * Generate the MFA Challenge for login
     */
    public function provideChallenge(User $user): void;

    /**
     * Verify and validate the MFA Challenge
     */
    public function verifyChallenge(User $user, TwoFactorLoginRequest $request): mixed;

    /**
     * Clear the MFA Setting for the user
     */
    public function destroy(User $user): void;
}
