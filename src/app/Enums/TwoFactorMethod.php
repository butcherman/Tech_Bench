<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum TwoFactorMethod: string
{
    // case Email = 'email';
    case Authenticator = 'authenticator';

    /**
     * Get a list of MFA methods and their setup routes.
     */
    public static function getMethods(): array
    {
        return array_map(fn (self $method) => [
            'name' => Str::ucfirst($method->value),
            'setupRoute' => route('two-factor.setup.create', $method->value),
        ], array_values(
            array_filter(self::cases(),
                fn (self $method) => config("auth.twoFa.methods.{$method->value}",
                    false
                )
            )));
    }
}
