<?php

namespace App\Observers;

use App\Models\UserVerificationCode;
use Illuminate\Support\Facades\Log;

class UserVerificationCodeObserver
{
    /**
     * Handle the UserVerificationCode "created" event.
     */
    public function created(UserVerificationCode $userVerificationCode): void
    {
        Log::info(
            'Generated New User Verification Code',
            $userVerificationCode->load('User')->toArray()
        );
    }

    /**
     * Handle the UserVerificationCode "updated" event.
     */
    public function updated(UserVerificationCode $userVerificationCode): void
    {
        Log::info(
            'Regenerated User Verification Code',
            $userVerificationCode->load('User')->toArray()
        );
    }

    /**
     * Handle the UserVerificationCode "deleted" event.
     */
    public function deleted(UserVerificationCode $userVerificationCode): void
    {
        Log::debug(
            'Expired or Used Verification Code Deleted',
            $userVerificationCode->toArray()
        );
    }
}
