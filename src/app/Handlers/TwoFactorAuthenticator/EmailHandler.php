<?php

namespace App\Handlers\TwoFactorAuthenticator;

use App\Actions\Fortify\TwoFactorLoginResponse;
use App\Contracts\TwoFactorMethodHandlerContract;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Mail\Auth\VerificationCodeMail;
use App\Models\User;
use App\Models\UserVerificationCode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class EmailHandler implements TwoFactorMethodHandlerContract
{
    public function __construct()
    {
        if (! $this->enabled()) {
            throw new InvalidMultiFactorAuthException(
                'Authenticator App MFA Method is not enabled.'
            );
        }
    }

    /**
     * Determine if VMA via email is enabled
     */
    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.email');
    }

    /**
     * Setup the MFA Method
     */
    public function setup(User $user): Response
    {
        if (session()->missing('has-code') || ! $user->UserVerificationCode) {
            $code = $this->generateCode($user);

            session()->put('has-code', true);

            Mail::to($user->email)->queue(
                new VerificationCodeMail($user, $code)
            );
        }

        return Inertia::render('Auth/TwoFactorSetupEmail');
    }

    /**
     * Verifify MFA Method
     */
    public function confirmSetup(User $user, TwoFactorLoginRequest $request): bool
    {
        $isValid = $this->verifyCode($user, $request->input('code'));

        if (! $isValid) {
            return false;
        }

        $user->two_factor_confirmed_at = NOW();
        $user->save();

        $this->killCode($user->UserVerificationCode);

        return true;
    }

    /**
     * Login challenge to the logging in user
     */
    public function provideChallenge(User $user): void
    {
        if (session()->missing('has-code') || ! $user->UserVerificationCode) {
            $code = $this->generateCode($user);

            session()->put('has-code', true);

            Mail::to($user->email)->queue(
                new VerificationCodeMail($user, $code)
            );
        }
    }

    /**
     * Validate the login challenge
     */
    public function verifyChallenge(User $user, TwoFactorLoginRequest $request): mixed
    {
        $valid = $this->verifyCode($user, $request->input('code'));

        if (! $valid) {
            return back()->withErrors('somethign went wrong');
        }

        Auth::login($user, $request->remember());

        $request->session()->regenerate();

        return app(TwoFactorLoginResponse::class);
    }

    /**
     * Remove the Authenticator App as a MFA Method for the user
     */
    public function destroy(User $user): void
    {
        $user->two_factor_via = null;
        $user->two_factor_confirmed_at = null;

        $user->save();
    }

    /**
     * Generate and save the Multi Factor code
     */
    private function generateCode(User $user): string
    {
        $code = (string) random_int(100000, 999999);

        $user->UserVerificationCode()->updateOrCreate(
            ['user_id' => $user->user_id],
            [
                'code' => $this->hashCode($code),
                'expires_at' => now()->addMinutes(
                    config('auth.twoFa.email.code_expiration', 10)
                ),
                'attempts' => 0,
            ]
        );

        return $code;
    }

    /**
     * Compare the submitted code vs. code in DB
     */
    private function verifyCode(User $user, string $code): bool
    {
        $verificationCode = $user->UserVerificationCode;

        if (! $verificationCode) {
            return false;
        }

        if ($verificationCode->isExpired()) {
            $this->killCode($verificationCode);

            return false;
        }

        if ($verificationCode->attempts >= config('auth.twoFa.email.max_attempts')) {
            $this->killCode($verificationCode);

            return false;
        }

        if (! hash_equals($verificationCode->code, $this->hashCode($code))) {
            $verificationCode->increment('attempts');

            return false;
        }

        return true;
    }

    /**
     * Delete the code and remove possible has-code session key
     */
    private function killCode(UserVerificationCode $verificationCode): void
    {
        session()->forget('has-code');
        $verificationCode->delete();
    }

    /**
     * Hash the code to keep it secure
     */
    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }
}
