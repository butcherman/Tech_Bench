<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;

class TwoFactorChallengeController extends Controller
{
    public function __construct(protected TwoFactorMethodRegistry $registry, protected TwoFactorService $svc) {}

    /**
     * Provide the 2FA Challenge
     */
    public function challenge(Request $request): Response
    {
        $user = $this->svc->getChallengedUser($request);
        $method = $user->getMfaMethod();
        $handler = $this->registry->get($method);

        $handler->provideChallenge($user);

        return Inertia::render('Auth/TwoFactorChallenge', [
            'via' => $method->value,
            'allow-remember' => config('auth.twoFa.allow_save_device'),
            'welcome-message' => fn () => config('app.welcome_message'),
            'home-links' => fn () => config('app.home_links'),
            'allow-oath' => fn () => config('services.azure.allow_login'),
            'public-link' => fn () => config('tech-tips.allow_public')
                ? [
                    'url' => route('publicTips.index'),
                    'text' => config('tech-tips.public_link_text'),
                ] : false,
        ]);

    }

    /**
     * Validate the 2FA Challange response
     */
    public function verify(TwoFactorLoginRequest $request)
    {
        // dd('submitted');
        // $user = $request->challengedUser();
        // $valid = $user->validateVerificationCode($request->input('code'));

        // if (! $valid) {
        //     return back()->withErrors([
        //         'code' => 'The provided code is invalid or has expired',
        //     ], 'mfa');
        // }

        // Auth::login($user, $request->remember());

        // return app(TwoFactorLoginResponse::class);

        $user = $this->svc->getChallengedUser($request);
        $method = $user->getMfaMethod();
        $handler = $this->registry->get($method);

        $handler->verifyChallenge($user, $request);
    }
}
