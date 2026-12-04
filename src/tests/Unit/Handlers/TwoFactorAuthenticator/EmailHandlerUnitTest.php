<?php

namespace Tests\Unit\Handlers\TwoFactorAuthenticator;

use App\Actions\Fortify\TwoFactorLoginResponse;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Handlers\TwoFactorAuthenticator\EmailHandler;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Mail\Auth\VerificationCodeMail;
use App\Models\User;
use App\Models\UserVerificationCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Inertia\Response;
use Tests\TestCase;

class EmailHandlerUnitTest extends TestCase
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
        config(['auth.twoFa.methods.email' => true]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        new EmailHandler;

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_enabled_email_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => false]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        new EmailHandler;

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_enabled(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $testObj = new EmailHandler;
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
        Mail::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $testObj = new EmailHandler;
        $res = $testObj->setup($user);

        $this->assertInstanceOf(Response::class, $res);

        Mail::assertQueued(VerificationCodeMail::class);
    }

    /*
    |---------------------------------------------------------------------------
    | confirmSetup()
    |---------------------------------------------------------------------------
    */
    public function test_confirm_setup(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertTrue($res);

        $this->assertDatabaseMissing('users', [
            'user_id' => $user->user_id,
            'two_factor_confirmed_at' => null,
        ]);

        $this->assertDatabaseMissing('user_verification_codes', [
            'user_id' => $user->user_id,
        ]);
    }

    public function test_confirm_setup_invalid_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 54321]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertFalse($res);

        $this->assertDatabaseHas('user_verification_codes', [
            'user_id' => $user->user_id,
            'attempts' => 1,
        ]);
    }

    public function test_confirm_setup_invalid_code_too_many_attempts(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 54321]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 5,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertFalse($res);

        $this->assertDatabaseMissing('user_verification_codes', [
            'user_id' => $user->user_id,
        ]);
    }

    public function test_confirm_setup_expired_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->subMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertFalse($res);

        $this->assertDatabaseMissing('user_verification_codes', [
            'user_id' => $user->user_id,
        ]);
    }

    public function test_confirm_setup_missing_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        $testObj = new EmailHandler;
        $res = $testObj->confirmSetup($user, $request);

        $this->assertFalse($res);
    }

    /*
    |---------------------------------------------------------------------------
    | provideChallenge()
    |---------------------------------------------------------------------------
    */
    public function test_provide_challenge(): void
    {
        Mail::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $testObj = new EmailHandler;
        $testObj->provideChallenge($user);

        Mail::assertQueued(VerificationCodeMail::class);
    }

    /*
    |---------------------------------------------------------------------------
    | verifyChallenge()
    |---------------------------------------------------------------------------
    */
    // public function test_verify_challenge(): void
    // {
    //     config(['auth.twoFa.enabled' => true]);
    //     config(['auth.twoFa.methods.email' => true]);

    //     /** @var User $user */
    //     $user = User::factory()->create();
    //     $request = new TwoFactorLoginRequest(['code' => 12345]);

    //     $this->mock(TwoFactorAuthenticatedSessionController::class, function (MockInterface $mock) use ($request) {
    //         $mock->shouldReceive('store')->with($request)->andReturn(app(TwoFactorConfirmedResponse::class));
    //     });

    //     $testObj = new EmailHandler;
    //     $res = $testObj->verifyChallenge($user, $request);

    //     $this->assertInstanceOf(TwoFactorConfirmedResponse::class, $res);
    // }

    public function test_verify_challenge(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);
        $request->setLaravelSession(app('session')->driver());

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(TwoFactorLoginResponse::class, $res);
    }

    public function test_verify_challenge_invalid_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 54321]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(RedirectResponse::class, $res);
    }

    public function test_verify_challenge_invalid_code_too_many_attempts(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 54321]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 5,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(RedirectResponse::class, $res);

        $this->assertDatabaseMissing('user_verification_codes', [
            'user_id' => $user->user_id,
        ]);
    }

    public function test_verify_challenge_expired_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        UserVerificationCode::create([
            'user_id' => $user->user_id,
            'code' => hash_hmac('sha256', 12345, config('app.key')),
            'expires_at' => now()->subMinutes(10),
            'attempts' => 0,
        ]);

        $testObj = new EmailHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(RedirectResponse::class, $res);

        $this->assertDatabaseMissing('user_verification_codes', [
            'user_id' => $user->user_id,
        ]);
    }

    public function test_verify_challenge_missing_code(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $request = new TwoFactorLoginRequest(['code' => 12345]);

        $testObj = new EmailHandler;
        $res = $testObj->verifyChallenge($user, $request);

        $this->assertInstanceOf(RedirectResponse::class, $res);
    }

    /*
    |---------------------------------------------------------------------------
    | destroy()
    |---------------------------------------------------------------------------
    */
    public function test_destroy(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_via' => 'email',
            'two_factor_secret' => 'random_secret',
            'two_factor_recovery_codes' => 'some_codes',
            'two_factor_confirmed_at' => now(),
        ]);

        $testObj = new EmailHandler;
        $testObj->destroy($user);

        $this->assertDatabaseHas('users', [
            'user_id' => $user->user_id,
            'two_factor_via' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }
}
