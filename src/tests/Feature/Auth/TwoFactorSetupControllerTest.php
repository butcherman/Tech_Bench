<?php

namespace Tests\Feature\Auth;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Enums\TwoFactorMethod;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Models\User;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class TwoFactorSetupControllerTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Invoke Method
    |---------------------------------------------------------------------------
    */
    public function test_invoke_as_guest_invalid(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.setup.index'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_invoke_as_guest_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.setup.index'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_invoke_as_guest(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);
        config(['tech-tips.allow_public' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withoutExceptionHandling()
            ->withSession([
                'login.id' => $user->user_id,
                'login.setup' => true,
            ])
            ->get(route('two-factor.setup.index'));

        $response->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/TwoFactorSetup')
                ->has('required')
                ->has('methods')
            );
    }

    public function test_invoke_as_guest_only_one_method_active(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);
        config(['auth.twoFa.methods.authenticator' => false]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])->get(route('two-factor.setup.index'));

        $response->assertStatus(302)
            ->assertRedirect(route('two-factor.setup.create', 'email'));
    }

    public function test_invoke_normal(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);
        config(['auth.twoFa.methods.authenticator' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('two-factor.setup.index'));

        $response->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/TwoFactorSetup')
                ->has('required')
                ->has('methods')
            );
    }

    public function test_invoke_only_one_method_active(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);
        config(['auth.twoFa.methods.authenticator' => false]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('two-factor.setup.index'));

        $response->assertStatus(302)
            ->assertRedirect(route('two-factor.setup.create', 'email'));
    }

    public function test_invoke_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);

        /** @var User $user */
        $user = User::factory()->create();

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->actingAs($user)
            ->withoutExceptionHandling()
            ->get(route('two-factor.setup.index'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    /*
    |---------------------------------------------------------------------------
    | Create Method
    |---------------------------------------------------------------------------
    */
    public function test_create_as_guest_invalid(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.setup.create', 'email'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_create_as_guest_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->get(route('two-factor.setup.create', 'email'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_create_as_guest(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withoutExceptionHandling()
            ->withSession([
                'login.id' => $user->user_id,
                'login.setup' => true,
            ])
            ->get(route('two-factor.setup.create', 'email'));

        $response->assertSuccessful();
    }

    public function test_create_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);

        /** @var User $user */
        $user = User::factory()->create();

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->actingAs($user)
            ->get(route('two-factor.setup.create', 'email'));

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_create(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();

        $response = $this->withoutExceptionHandling()
            ->actingAs($user)
            ->get(route('two-factor.setup.create', 'email'));

        $response->assertSuccessful();
    }

    /*
    |---------------------------------------------------------------------------
    | Store Method
    |---------------------------------------------------------------------------
    */
    public function test_store_as_guest_invalid(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $data = ['code' => 12345];

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->post(route('two-factor.setup.store', 'email'), $data);

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_store_as_guest_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);

        $data = ['code' => 12345];

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->withoutExceptionHandling()
            ->post(route('two-factor.setup.store', 'email'), $data);

        $response->assertStatus(500);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    public function test_store_as_guest_return_true(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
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
        $handler->shouldReceive('confirmSetup')
            ->once()
            ->andReturn(response()->json(['success' => true]));

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])
            ->post(route('two-factor.setup.create', 'authenticator'), $data);

        $response->assertSuccessful();
    }

    public function test_store_as_guest_return_false(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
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
        $handler->shouldReceive('confirmSetup')
            ->once()
            ->andReturn(false);

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])
            ->post(route('two-factor.setup.create', 'authenticator'), $data);

        $response->assertStatus(302);
    }

    public function test_store_as_guest_return_response(): void
    {
        Event::fake();

        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create();
        $data = ['code' => '12345'];

        $handler = Mockery::mock(TwoFactorMethodHandlerContract::class);
        $registry = Mockery::mock(TwoFactorMethodRegistry::class);
        $svc = Mockery::mock(TwoFactorService::class);

        $this->app->instance(TwoFactorMethodRegistry::class, $registry);
        $this->app->instance(TwoFactorService::class, $svc);

        $svc->shouldReceive('getChallengedUser')->twice()->andReturn($user);
        $registry->shouldReceive('get')
            ->once()
            ->with(TwoFactorMethod::Authenticator)
            ->andReturn($handler);
        $handler->shouldReceive('confirmSetup')
            ->once()
            ->andReturn(true);

        $response = $this->withSession([
            'login.id' => $user->user_id,
            'login.setup' => true,
        ])
            ->post(route('two-factor.setup.create', 'authenticator'), $data);

        $response->assertStatus(302);

        Event::assertDispatched(Login::class);
    }

    /*
    |---------------------------------------------------------------------------
    | Destroy Method
    |---------------------------------------------------------------------------
    */
    public function test_destroy_guest(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        $response = $this->delete(route('two-factor.setup.destroy', ['email', 'random']));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_destroy(): void
    {
        config(['auth.twoFa.enabled' => true]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create(
            ['two_factor_confirmed_at' => now(),
                'two_factor_via' => 'email']
        );

        $response = $this->actingAs($user)
            ->delete(route('two-factor.setup.destroy', ['email', $user->username]));

        $response->assertStatus(302)
            ->assertSessionHas('success', 'Two Factor Reset');
    }

    public function test_destroy_feature_disabled(): void
    {
        Exceptions::fake();

        config(['auth.twoFa.enabled' => false]);
        config(['auth.twoFa.methods.email' => true]);

        /** @var User $user */
        $user = User::factory()->create(
            ['two_factor_confirmed_at' => now(),
                'two_factor_via' => 'email']
        );

        $this->expectException(InvalidMultiFactorAuthException::class);

        $response = $this->actingAs($user)
            ->withoutExceptionHandling()
            ->delete(route('two-factor.setup.destroy', ['email', $user->username]));

        $response->assertStatus(302)
            ->assertSessionHas('success', 'Two Factor Reset');

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }
}
