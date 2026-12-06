<?php

namespace Tests\Unit\Services\Auth;

use App\Enums\TwoFactorMethod;
use App\Handlers\TwoFactorAuthenticator\AuthenticatorHandler;
use App\Handlers\TwoFactorAuthenticator\EmailHandler;
use App\Services\Auth\TwoFactorMethodRegistry;
use Tests\TestCase;

class TwoFactorMethodRegistryUnitTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | get()
    |---------------------------------------------------------------------------
    */
    public function test_get_authenticator(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        $testObj = new TwoFactorMethodRegistry;
        $res = $testObj->get(TwoFactorMethod::Authenticator);

        $this->assertInstanceOf(AuthenticatorHandler::class, $res);
    }

    public function test_get_email(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $testObj = new TwoFactorMethodRegistry;
        $res = $testObj->get(TwoFactorMethod::Email);

        $this->assertInstanceOf(EmailHandler::class, $res);
    }
}
