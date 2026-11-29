<?php

namespace App\Actions\MFA;

use App\Contracts\TwoFactorMethodHandlerContract;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatorHandler implements TwoFactorMethodHandlerContract
{
    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.authenticator');
    }

    public function setup(): Response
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

    public function sendChallenge(): void
    {
        throw new \Exception('Not implemented');
    }

    public function verifyChallenge(): bool
    {
        throw new \Exception('Not implemented');
    }
}
