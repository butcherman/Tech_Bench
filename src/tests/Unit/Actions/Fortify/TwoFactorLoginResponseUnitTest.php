<?php

namespace Tests\Unit\Actions\Fortify;

use App\Actions\Fortify\TwoFactorLoginResponse;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

class TwoFactorLoginResponseUnitTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected TwoFactorLoginResponse $action;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->action = new TwoFactorLoginResponse;
    }

    public function test_it_redirects_after_successful_two_factor_login(): void
    {
        $request = Request::create('/two-factor-challenge', 'POST');

        $request->setUserResolver(fn () => $this->user);

        $request->setLaravelSession(
            app('session')->driver()
        );

        $response = $this->action->toResponse($request);

        $this->assertEquals(
            302,
            $response->getStatusCode()
        );

        $this->assertEquals(
            Fortify::redirects('login'),
            parse_url($response->getTargetUrl(), PHP_URL_PATH)
        );

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_it_creates_a_remember_device_token(): void
    {
        $request = Request::create('/two-factor-challenge', 'POST', [
            'remember_device' => true,
        ]);

        $request->headers->set(
            'User-Agent',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36'
        );

        $request->setUserResolver(fn () => $this->user);

        $request->setLaravelSession(
            app('session')->driver()
        );

        $response = $this->action->toResponse($request);

        $this->assertEquals(302, $response->getStatusCode());

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $this->user->user_id,
        ]);

        $deviceToken = DeviceToken::where('user_id', $this->user->user_id)
            ->first();

        $this->assertNotNull($deviceToken);

        $this->assertEquals(60, strlen($deviceToken->token));

        $this->assertNotEmpty($deviceToken->type);
        $this->assertNotEmpty($deviceToken->browser);
        $this->assertNotEmpty($deviceToken->os);

        $this->assertNotNull($response->headers->getCookies());
    }

    public function test_it_returns_json_response_without_remember_device(): void
    {
        $request = Request::create('/two-factor-challenge', 'POST');

        $request->headers->set('Accept', 'application/json');

        $request->setUserResolver(fn () => $this->user);

        $request->setLaravelSession(
            app('session')->driver()
        );

        $response = $this->action->toResponse($request);

        $this->assertEquals(204, $response->getStatusCode());

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_it_returns_json_response_with_remember_device(): void
    {
        $request = Request::create('/two-factor-challenge', 'POST', [
            'remember_device' => true,
        ]);

        $request->headers->set('Accept', 'application/json');

        $request->headers->set(
            'User-Agent',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36'
        );

        $request->setUserResolver(fn () => $this->user);

        $request->setLaravelSession(
            app('session')->driver()
        );

        $response = $this->action->toResponse($request);

        $this->assertEquals(204, $response->getStatusCode());

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $this->user->user_id,
        ]);

        $this->assertEmpty($response->headers->getCookies());
    }
}
