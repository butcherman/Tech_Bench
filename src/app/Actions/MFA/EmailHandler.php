<?php

namespace App\Actions\MFA;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Mail\Auth\VerificationCodeMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class EmailHandler implements TwoFactorMethodHandlerContract
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.email');
    }

    public function setup(User $user): Response
    {
        $this->sendChallenge($user);

        return Inertia::render('Auth/TwoFactorSetupEmail');
    }

    public function verify(User $user, string $code): bool
    {
        // throw new \Exception('Not implemented');

        return $this->verifyChallenge($user, $code);
    }

    public function sendChallenge(User $user): void
    {
        $code = (string) random_int(100000, 999999);

        $user->UserVerificationCode()->updateOrCreate(
            ['user_id' => $user->user_id],
            [
                'code' => $this->hashCode($code),
                'expires_at' => now()->addMinutes(
                    config('auth.twoFa.email.code_expiration')
                ),
                'attempts' => 0,
            ]
        );

        Mail::to($user->email)->queue(
            new VerificationCodeMail($user, $code)
        );
    }

    public function verifyChallenge(User $user, string $code): bool
    {
        $validationCode = $user->UserVerificationCode;

        // If no code is present
        if (! $validationCode) {
            return false;
        }

        // If the code is expired
        if ($validationCode->isExpired()) {
            $validationCode->delete();

            return false;
        }

        // If too many attempts have been tried
        if ($validationCode->attempts > config('auth.twoFa.email.max_attempts')) {
            $validationCode->delete();

            return false;
        }

        // Check the hash
        if (! hash_equals($validationCode->code, $this->hashCode($code))) {
            $validationCode->increment('attempts');

            return false;
        }

        $validationCode->delete();

        return true;
    }

    protected function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }
}
