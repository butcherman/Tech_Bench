<?php

namespace App\Handlers\TwoFactorAuthenticator;

use App\Contracts\TwoFactorMethodHandlerContract;
use App\Exceptions\Auth\InvalidMultiFactorAuthException;
use App\Http\Requests\Auth\TwoFactorLoginRequest;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;

class AuthenticatorHandler implements TwoFactorMethodHandlerContract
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
     * Determine if Authenticator App is enabled
     */
    public function enabled(): bool
    {
        return config('auth.twoFa.enabled') &&
            config('auth.twoFa.methods.authenticator');
    }

    /**
     * Setup the Authenticator App
     */
    public function setup(User $user): Response
    {
        app(EnableTwoFactorAuthentication::class)($user);

        return Inertia::render('Auth/TwoFactorSetupAuthenticator', [
            'qrCodeImage' => $user->twoFactorQrCodeSvg(),
            'qrUrl' => $user->twoFactorQrCodeUrl(),
        ]);
    }

    /**
     * Verification by Authenticator App is passed to Fortify
     */
    public function confirmSetup(User $user, TwoFactorLoginRequest $request): bool
    {
        app(ConfirmTwoFactorAuthentication::class)(
            $user,
            $request->input('code')
        );

        return true;
    }

    /**
     * Login challenge is provided by Fortify
     *
     * @codeCoverageIgnore
     */
    public function provideChallenge(User $user): void {}

    /**
     * Login challenge is verified by Fortify
     */
    public function verifyChallenge(User $user, TwoFactorLoginRequest $request): mixed
    {
        return app(TwoFactorAuthenticatedSessionController::class)
            ->store($request);
    }

    /**
     * Remove the Authenticator App as a MFA Method for the user
     */
    public function destroy(User $user): void
    {
        $user->two_factor_via = null;
        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->two_factor_confirmed_at = null;

        $user->save();
    }
}
