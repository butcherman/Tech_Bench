<?php

namespace App\Actions\MFA;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatorHandler implements TwoFactorMethodHandlerContract
{
    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.authenticator');
    }

    public function setup(User $user): Response
    {
        return Inertia::render('Auth/TwoFactorSetupAuthenticator');
    }

    /**
     * Verify is not used as Fortify will handle verification (for now)
     */
    public function verify(): bool
    {
        throw new \Exception('Not implemented');
    }

    /**
     * Fortify will handle the challenge
     */
    public function sendChallenge(User $user): void {}

    public function verifyChallenge(): bool
    {
        throw new \Exception('Not implemented');
    }
}
