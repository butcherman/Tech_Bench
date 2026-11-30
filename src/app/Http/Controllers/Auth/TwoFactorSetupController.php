<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\TwoFactorConfirmedResponse;
use App\Enums\TwoFactorMethod;
use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactorMethodRegistry;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TwoFactorSetupController extends Controller
{
    public function __construct(protected TwoFactorMethodRegistry $registry, protected TwoFactorService $svc) {}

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
        ]);
    }

    /**
     * Show the form for setting up the selected MFA Method
     */
    public function create(Request $request, TwoFactorMethod $method): Response
    {
        $handler = $this->registry->get($method);

        if (! $handler->enabled()) {
            // TODO - Throw Exception
            abort(404);
        }

        $request->session()->put('two_factor.setup', true);
        $request->session()->put('two_factor.via', $method->value);

        return $handler->setup($request->user());
    }

    /**
     * Validate and save the selected MFA Method
     */
    public function store(Request $request, TwoFactorMethod $method)
    {
        $handler = $this->registry->get($method);

        if (! $handler->enabled()) {
            // TODO - Throw Exception
            abort(404);
        }

        $res = $handler->verify($request->user(), $request->input('code'));

        if ($res) {
            return app(TwoFactorConfirmedResponse::class)->toResponse($request);
        }
    }
}
