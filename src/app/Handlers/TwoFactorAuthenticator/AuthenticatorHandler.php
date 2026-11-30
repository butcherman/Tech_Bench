<?php

namespace App\Handlers\TwoFactorAuthenticator;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatorHandler implements TwoFactorMethodHandlerContract
{
    public function __construct()
    {
        if (! $this->enabled()) {
            throw new InvalidMultiFactorAuthException(
                'Authenticator App MFA Method is not enabled.'
            );
        }
    }

    /**
     * Determine if Authenticator App is enabled
     */
    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.authenticator');
    }

    /**
     * Setup the Authenticator App
     */
    public function setup(User $user): Response
    {
        return Inertia::render('Auth/TwoFactorSetupAuthenticator');
    }

    /**
     * Verification by Authenticator App is passed to Fortify
     */
    public function confirmSetup(User $user, TwoFactorLoginRequest $request): bool
    {
        throw new \Exception('Not implemented');
    }
}
