<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TwoFactorChallengeController extends Controller
{
    public function __construct(
        protected TwoFactorMethodRegistry $registry,
        protected TwoFactorService $svc
    ) {
        Inertia::share([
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

        ]);

    }

    /**
     * Validate the 2FA Challange response
     */
    public function verify(TwoFactorLoginRequest $request): mixed
    {
        $user = $this->svc->getChallengedUser($request);
        $method = $user->getMfaMethod();

        throw_if(
            is_null($method),
            InvalidMultiFactorAuthException::class,
            'User '.$user->fullName.' is trying to submit Multifactor Verification without  a method set'
        );

        $handler = $this->registry->get($method);

        return $handler->verifyChallenge($user, $request);
    }
}
