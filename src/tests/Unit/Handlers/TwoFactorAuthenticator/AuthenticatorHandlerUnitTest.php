<?php

namespace Tests\Unit\Handlers\TwoFactorAuthenticator;

use App\Actions\Fortify\TwoFactorConfirmedResponse;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Handlers\TwoFactorAuthenticator\AuthenticatorHandler;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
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

    /*
    |---------------------------------------------------------------------------
    | verifyChallenge()
    |---------------------------------------------------------------------------
    */
    public function test_verify_challenge(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        $this->mock(TwoFactorAuthenticatedSessionController::class, function (MockInterface $mock) use ($request) {
            $mock->shouldReceive('store')->with($request)->andReturn(app(TwoFactorConfirmedResponse::class));
        });

        $testObj = new AuthenticatorHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(TwoFactorConfirmedResponse::class, $res);
    }

    /*
    |---------------------------------------------------------------------------
    | destroy()
    |---------------------------------------------------------------------------
    */
    public function test_destroy(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_via' => 'authenticator',
            'two_factor_secret' => 'random_secret',
            'two_factor_recovery_codes' => 'some_codes',
            'two_factor_confirmed_at' => now(),
        ]);

        $testObj = new AuthenticatorHandler;
        $testObj->destroy($user);

        $this->assertDatabaseHas('users', [
            'user_id' => $user->user_id,
            'two_factor_via' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }
}
