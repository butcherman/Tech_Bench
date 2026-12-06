<?php

namespace Tests\Unit\Actions\Fortify;

use App\Actions\Fortify\TwoFactorConfirmedResponse;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Mockery\Mock;
use Tests\TestCase;

class TwoFactorConfirmedResponseUnitTest extends TestCase
{
    protected TwoFactorConfirmedResponse $action;

    protected User $user;

    protected Request $request;

    /**
     * @var TwoFactorService & Mock
     */
    protected TwoFactorService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = new TwoFactorConfirmedResponse;

        $this->user = User::factory()->create();

        $this->request = Request::create(
            '/two-factor/setup/confirm',
            'POST'
        );

        $this->request->setLaravelSession(
            app('session')->driver()
        );

        $this->request->session()->put([
            'login.id' => $this->user->id,
            'login.remember' => false,
            'login.setup' => true,
            'two_factor.setup' => true,
            'two_factor.via' => 'authenticator',
        ]);

        $this->service = Mockery::mock(TwoFactorService::class);

        $this->app->instance(
            TwoFactorService::class,
            $this->service
        );
    }

    public function test_it_throws_exception_when_challenged_user_is_missing(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->with($this->request)
            ->andReturn(null);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $this->action->toResponse($this->request);
    }

    public function test_it_saves_the_selected_mfa_method(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(true);

        $this->action->toResponse($this->request);

        $this->assertDatabaseHas('users', [
            'user_id' => $this->user->user_id,
            'two_factor_via' => 'authenticator',
        ]);
    }

    public function test_it_logs_in_the_challenged_user_when_not_already_authenticated(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(false);

        Auth::shouldReceive('login')
            ->once()
            ->with($this->user, false);

        $this->action->toResponse($this->request);
    }

    public function test_it_honors_the_remember_me_selection(): void
    {
        $this->request->session()->put('login.remember', true);

        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(false);

        Auth::shouldReceive('login')
            ->once()
            ->with($this->user, true);

        $this->action->toResponse($this->request);
    }

    public function test_it_does_not_log_in_again_when_user_is_already_authenticated(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(true);

        Auth::shouldReceive('login')
            ->never();

        $this->action->toResponse($this->request);
    }

    public function test_it_clears_mfa_session_values_and_flashes_success(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(true);

        $this->action->toResponse($this->request);

        $session = $this->request->session();

        $this->assertNull($session->get('login.id'));
        $this->assertNull($session->get('login.remember'));
        $this->assertNull($session->get('login.setup'));
        $this->assertNull($session->get('two_factor.setup'));
        $this->assertNull($session->get('two_factor.via'));

        $this->assertSame(
            'MFA Setup Complete',
            $session->get('success')
        );
    }

    public function test_it_redirects_to_the_intended_destination(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(true);

        $this->request->session()->put(
            'url.intended',
            route('admin.user.user-settings.edit')
        );

        $response = $this->action->toResponse($this->request);

        $this->assertSame(
            route('admin.user.user-settings.edit'),
            $response->getTargetUrl()
        );
    }

    public function test_it_redirects_to_dashboard_when_no_intended_destination_exists(): void
    {
        $this->service
            ->shouldReceive('getChallengedUser')
            ->once()
            ->andReturn($this->user);

        Auth::shouldReceive('check')
            ->once()
            ->andReturn(true);

        $response = $this->action->toResponse($this->request);

        $this->assertSame(
            route('dashboard'),
            $response->getTargetUrl()
        );
    }
}
