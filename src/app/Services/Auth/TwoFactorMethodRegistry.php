<?php

namespace App\Services\Auth;

use App\Actions\MFA\EmailHandler;
use App\Contracts\TwoFactorMethodHandlerContract;
use App\Enums\TwoFactorMethod;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Handlers\TwoFactorAuthenticator\AuthenticatorHandler;

class TwoFactorMethodRegistry
{
    public function get(TwoFactorMethod $method): TwoFactorMethodHandlerContract
    {
        $handler = match ($method) {
            TwoFactorMethod::Authenticator => AuthenticatorHandler::class,
            // TwoFactorMethod::Email => EmailHandler::class,
            default => null,
        };

        if (is_null($handler)) {
            throw new InvalidMultiFactorAuthException(
                'No matching handler was found for method - '.$method->value
            );
        }

        return app($handler);
    }
}
