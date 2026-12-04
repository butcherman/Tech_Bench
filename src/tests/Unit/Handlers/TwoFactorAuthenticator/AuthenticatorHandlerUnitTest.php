<?php

namespace Tests\Unit\Handlers\TwoFactorAuthenticator;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Handlers\TwoFactorAuthenticator\AuthenticatorHandler;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Mockery\MockInterface;
use Tests\TestCase;

class AuthenticatorHandlerUnitTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | enabled()
    |---------------------------------------------------------------------------
    */
    public function test_enabled_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);
        config(['auth.twoFa.methods.authenticator' => true]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        new AuthenticatorHandler;

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_enabled_authenticator_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => false]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        new AuthenticatorHandler;

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_enabled(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        $testObj = new AuthenticatorHandler;
        $res = $testObj->enabled();

        $this->assertTrue($res);
    }

    /*
    |---------------------------------------------------------------------------
    | setup()
    |---------------------------------------------------------------------------
    */
    public function test_setup(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $testObj = new AuthenticatorHandler;
        $res = $testObj->setup($user);

        $this->assertInstanceOf(Response::class, $res);
    }

    /*
    |---------------------------------------------------------------------------
    | confirmSetup()
    |---------------------------------------------------------------------------
    */
    public function test_confirm_setup(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        $this->mock(ConfirmTwoFactorAuthentication::class, function (MockInterface $mock) {
            $mock->shouldReceive('__invoke')->once()->andReturnTrue();
        });

        $testObj = new AuthenticatorHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertTrue($res);
    }
}
