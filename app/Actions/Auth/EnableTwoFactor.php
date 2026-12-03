<?php

namespace App\Actions\Auth;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\Totp;

/**
 * Step 1 of 2FA setup: create a secret. It only takes effect after ConfirmTwoFactor.
 */
class EnableTwoFactor
{
    /**
     * @return array{secret: string, otpauth_uri: string}
     */
    public function handle(User $user): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw BusinessRuleException::make('TWO_FACTOR_ALREADY_ENABLED');
        }

        $secret = Totp::generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return [
            'secret' => $secret,
            'otpauth_uri' => Totp::provisioningUri($secret, $user->email, config('kalemon.two_factor_issuer')),
        ];
    }
}
