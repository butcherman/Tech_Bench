<?php

namespace App\Services\Auth;

use App\Actions\MFA\AuthenticatorHandler;
use App\Actions\MFA\EmailHandler;
use App\Contracts\TwoFactorMethodHandlerContract;
use App\Enums\TwoFactorMethod;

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
            // TODO - Proper Exception
            throw new \Exception('invalid method handler');
        }

        return app($handler);
    }
}
