<?php

namespace App\Actions\MFA;

use App\Contracts\TwoFactorMethodHandlerContract;

class EmailHandler implements TwoFactorMethodHandlerContract
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.email');
    }

    public function setup(): mixed
    {
        throw new \Exception('Not implemented');
    }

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
