<?php

namespace App\Services\Auth;

use App\Enums\TwoFactorMethod;
use App\Models\User;
use Illuminate\Http\Request;

class TwoFactorService
{
    /**
     * Get the user trying to authenticate
     */
    public function getChallengedUser(Request $request): ?User
    {
        if ($request->user()) {
            return $request->user();
        }

        $userId = $request->session()->get('login.id');
        $user = User::find($userId);

        if (! $user) {
            // TODO - Throw no challenging user exception
            return null;
        }

        return $user;
    }

    /**
     * Get the method we will be using for 2FA
     */
    // public function getMfaMethod(User $user)
    // {
    //     return TwoFactorMethod::tryFrom($user->two_factor_via);
    // }

    /**
     * Check for verification process and complete the necessary steps
     */
    // public function provideChallenge(User $user)
    // {
    //     $via = $this->getMfaMethod($user);

    //     if ($via === TwoFactorMethod::Email) {
    //         $user->generateVerificationCode();
    //     }
    // }
}
