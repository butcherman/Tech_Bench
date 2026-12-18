<?php

namespace Tests\Feature\Auth;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Enums\TwoFactorMethod;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Models\User;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Support\Facades\Exceptions;
use Mockery;
use Tests\TestCase;

class TwoFactorChallengeControllerTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Challenge Method
    |---------------------------------------------------------------------------
    */
    public function test_challenge_as_guest_invalid(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.login'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();

    }

    public function test_challenge_as_guest_feature_disabled(): void
    {
        config(['auth.twoFa.enabled' => false]);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.login'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();

    }

    public function test_challenge_as_guest(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);
        config(['tech-tips.allow_public' => true]);

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_confirmed_at' => now(),
            'two_factor_via' => 'email',
        ]);

        $response = $this->withoutExceptionHandling()
            ->withSession([
                'login.id' => $user->user_id,
                'login.setup' => true,
            ])
            ->get(route('two-factor.login'));

        $response->assertSuccessful();
    }

    /*
    |---------------------------------------------------------------------------
    | Verify Method
    |---------------------------------------------------------------------------
    */
    public function test_verify_invalid(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        Exceptions::fake();

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->post(route('two-factor.login.store'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_verify_feature_disabled(): void
    {
        config(['auth.twoFa.enabled' => false]);

        Exceptions::fake();

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_confirmed_at' => now(),
            'two_factor_via' => 'authenticator',
        ]);
        $data = ['code' => '12345'];

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->withSession([
                'login.id' => $user->user_id,
                'login.setup' => true,
            ])
            ->post(route('two-factor.login.store'), $data);

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_verify_no_method_set(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        Exceptions::fake();

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_confirmed_at' => now(),
        ]);
        $data = ['code' => '12345'];

        $registry = Mockery::mock(TwoFactorMethodRegistry::class);
        $svc = Mockery::mock(TwoFactorService::class);

        $this->app->instance(TwoFactorMethodRegistry::class, $registry);
        $this->app->instance(TwoFactorService::class, $svc);

        $svc->shouldReceive('getChallengedUser')->once()->andReturn($user);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])
            ->withoutExceptionHandling()
            ->post(route('two-factor.login.store'), $data);

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_verify(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create([
            'two_factor_confirmed_at' => now(),
            'two_factor_via' => 'authenticator',
        ]);
        $data = ['code' => '12345'];

        $handler = Mockery::mock(TwoFactorMethodHandlerContract::class);
        $registry = Mockery::mock(TwoFactorMethodRegistry::class);
        $svc = Mockery::mock(TwoFactorService::class);

        $this->app->instance(TwoFactorMethodRegistry::class, $registry);
        $this->app->instance(TwoFactorService::class, $svc);

        $svc->shouldReceive('getChallengedUser')->once()->andReturn($user);
        $registry->shouldReceive('get')
            ->once()
            ->with(TwoFactorMethod::Authenticator)
            ->andReturn($handler);
        $handler->shouldReceive('verifyChallenge')
            ->once()
            ->andReturn(response()->json(['success' => true]));

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])
            ->post(route('two-factor.login.store'), $data);

        $response->assertSuccessful();
    }
}
