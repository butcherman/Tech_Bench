<?php

namespace Tests\Unit\Services\Auth;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

class TwoFactorServiceUnitTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | getChallengedUser()
    |---------------------------------------------------------------------------
    */
    public function test_get_challenged_user(): void
    {
        $user = User::factory()->create();
        $request = $this->request();
        $request->session()->put('login.id', $user->user_id);

        $testObj = new TwoFactorService;
        $response = $testObj->getChallengedUser($request);

        $this->assertEquals(
            $response->makeHidden('two_factor_confirmed_at')->toArray(),
            $user->toArray()
        );
    }

    public function test_get_challenged_user_logged_in(): void
    {
        $user = User::factory()->create();
        $request = $this->request();
        $request->setUserResolver(fn () => $user);

        $testObj = new TwoFactorService;
        $response = $testObj->getChallengedUser($request);

        $this->assertEquals(
            $response->makeHidden('two_factor_confirmed_at')->toArray(),
            $user->toArray()
        );
    }

    public function test_get_challenged_user_invalid(): void
    {
        Exceptions::fake();

        $request = $this->request();
        $request->session()->put('login.id', 9999);

        $this->expectException(InvalidMultiFactorAuthException::class);

        $testObj = new TwoFactorService;
        $testObj->getChallengedUser($request);

        Exceptions::assertReported(InvalidMultiFactorAuthException::class);
    }

    /*
    |---------------------------------------------------------------------------
    | destroyDeviceToken()
    |---------------------------------------------------------------------------
    */
    public function test_destroy_device_token(): void
    {
        /** @var User $user */
        $user = User::factory()->has(DeviceToken::factory()->count(3))->create();
        $token = $user->DeviceTokens[0];

        $testObj = new TwoFactorService;
        $testObj->destroyDeviceToken($token);

        $this->assertDatabaseMissing(
            'device_tokens',
            $token->only(['user_id', 'device_id'])
        );
    }

    /*
    |---------------------------------------------------------------------------
    | Testing Methods
    |---------------------------------------------------------------------------
    */
    private function request(): Request
    {
        $request = Request::create('/login', 'POST');

        $request->setLaravelSession(
            app('session')->driver()
        );

        return $request;
    }
}
