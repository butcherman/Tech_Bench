<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\TwoFactorConfirmedResponse;
use App\Enums\TwoFactorMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Models\User;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TwoFactorSetupController extends Controller
{
    public function __construct(
        protected TwoFactorMethodRegistry $registry,
        protected TwoFactorService $svc
    ) {}

    /**
     * Show a list of available MFA Methods
     */
    public function index(): Response|RedirectResponse
    {
        $methods = TwoFactorMethod::getMethods();

        if (count($methods) === 1) {
            return redirect($methods[0]['setupRoute']);
        }

        return Inertia::render('Auth/TwoFactorSetup', [
            'required' => config('auth.twoFa.required'),
            'methods' => $methods,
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
     * Show the form for setting up the selected MFA Method
     */
    public function create(Request $request, TwoFactorMethod $method): Response
    {
        $handler = $this->registry->get($method);

        $request->session()->put('two_factor.setup', true);
        $request->session()->put('two_factor.via', $method->value);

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

        return $handler->setup($this->svc->getChallengedUser($request));
    }

    /**
     * Validate and save the selected MFA Method
     */
    public function store(TwoFactorLoginRequest $request, TwoFactorMethod $method): mixed
    {
        $handler = $this->registry->get($method);

        $result = $handler->confirmSetup($this->svc->getChallengedUser($request), $request);

        // The handler delegated to another controller (Fortify).
        if (! is_bool($result)) {
            return $result;
        }

        // The handler performed its own verification.
        if (! $result) {
            return back()
                ->withErrors(
                    ['code' => 'The provided code is invalid'],
                    'form_error'
                );
        }

        return app(TwoFactorConfirmedResponse::class);
    }

    /**
     * Remove the MFA Method from the user
     */
    public function destroy(TwoFactorMethod $method, User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        $handler = $this->registry->get($method);

        $handler->destroy($user);

        return back()->with('success', 'Two Factor Reset');
    }
}
