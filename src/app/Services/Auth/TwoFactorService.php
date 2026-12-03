<?php

namespace App\Services\Auth;

use App\Models\DeviceToken;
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
     * Remove a device token
     */
    public function destroyDeviceToken(DeviceToken $token): void
    {
        $token->delete();
    }
}
