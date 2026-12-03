<?php

namespace App\Actions\Fortify;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse as TwoFactorConfirmedResponseContract;

class TwoFactorConfirmedResponse implements TwoFactorConfirmedResponseContract
{
    /**
     * Finalize the 2FA Setup
     *
     * @param  Request  $request
     */
    public function toResponse($request)
    {
        $user = app(TwoFactorService::class)
            ->getChallengedUser($request);

        if (! $user) {
            throw new InvalidMultiFactorAuthException(
                'Challenged User is missing from session'
            );
        }

        $via = $request->session()->get('two_factor.via');
        $remember = $request->session()->get('login.remember', false);

        $user->two_factor_via = $via;
        $user->save();

        if (! Auth::check()) {
            Auth::login($user, $remember);

            $request->session()->regenerate();
        }

        $request->session()->forget([
            'login.id',
            'login.remember',
            'login.setup',
            'two_factor.setup',
            'two_factor.via',
        ]);

        $request->session()->flash('success', 'MFA Setup Complete');

        return redirect()->intended(route('dashboard'));
    }
}
