<?php

namespace App\Services\Auth;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Enums\TwoFactorMethod;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Handlers\TwoFactorAuthenticator\AuthenticatorHandler;
use App\Handlers\TwoFactorAuthenticator\EmailHandler;

class TwoFactorMethodRegistry
{
    public function get(TwoFactorMethod $method): TwoFactorMethodHandlerContract
    {
        $handler = match ($method) {
            TwoFactorMethod::Authenticator => AuthenticatorHandler::class,
            TwoFactorMethod::Email => EmailHandler::class,
            // @codeCoverageIgnoreStart
            default => null,
            // @codeCoverageIgnoreEnd
        };

        if (is_null($handler)) {
            // @codeCoverageIgnoreStart
            throw new InvalidMultiFactorAuthException(
                'No matching handler was found for method - '.$method->value
            );
            // @codeCoverageIgnoreEnd
        }

        return app($handler);
    }
}
