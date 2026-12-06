<?php

namespace App\Services\Auth;

use App\Exceptions\Auth\InvalidMultiFactorAuthException;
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
            throw new InvalidMultiFactorAuthException('No Challenged User found');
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
