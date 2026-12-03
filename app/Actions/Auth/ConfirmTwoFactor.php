<?php

namespace App\Actions\Auth;

use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\Audit;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 2 of 2FA setup: verify the first code, switch 2FA on, hand out recovery codes once.
 */
class ConfirmTwoFactor
{
    /**
     * @return list<string> the recovery codes (shown to the user only now)
     */
    public function handle(User $user, string $code): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw BusinessRuleException::make('TWO_FACTOR_ALREADY_ENABLED');
        }

        if ($user->two_factor_secret === null) {
            throw BusinessRuleException::make('TWO_FACTOR_NOT_STARTED');
        }

        if (! Totp::verify($user->two_factor_secret, $code)) {
            throw BusinessRuleException::make('INVALID_TWO_FACTOR_CODE', 422);
        }

        $recoveryCodes = collect(range(1, 8))
            ->map(fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();

        DB::transaction(function () use ($user, $recoveryCodes): void {
            $user->forceFill([
                'two_factor_recovery_codes' => $recoveryCodes,
                'two_factor_confirmed_at' => now(),
            ])->save();

            Audit::record('user.two_factor_enabled', AuditCategory::Access, $user, $user->email);
        });

        return $recoveryCodes;
    }
}
