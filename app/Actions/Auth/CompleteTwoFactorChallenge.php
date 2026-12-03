<?php

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;

/**
 * Second login step: a TOTP code (or a one-time recovery code) for the challenge token.
 */
class CompleteTwoFactorChallenge
{
    public function __construct(private IssueAccessToken $issueAccessToken) {}

    /**
     * @return array{user: User, token: string}
     */
    public function handle(string $challengeToken, ?string $code, ?string $recoveryCode, string $deviceName): array
    {
        $user = $this->userFromChallenge($challengeToken);

        $passed = $code !== null
            ? Totp::verify((string) $user->two_factor_secret, $code)
            : $this->consumeRecoveryCode($user, (string) $recoveryCode);

        if (! $passed) {
            throw BusinessRuleException::make('INVALID_TWO_FACTOR_CODE', 422);
        }

        return ['user' => $user, 'token' => $this->issueAccessToken->handle($user, $deviceName)];
    }

    private function userFromChallenge(string $challengeToken): User
    {
        try {
            $payload = json_decode(Crypt::decryptString($challengeToken), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw BusinessRuleException::make('TWO_FACTOR_CHALLENGE_EXPIRED', 422);
        }

        $user = User::query()->find($payload['user_id'] ?? null);

        if ($user === null || ($payload['expires_at'] ?? 0) < now()->timestamp || ! $user->hasTwoFactorEnabled()) {
            throw BusinessRuleException::make('TWO_FACTOR_CHALLENGE_EXPIRED', 422);
        }

        if ($user->status !== UserStatus::Active) {
            throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403);
        }

        return $user;
    }

    private function consumeRecoveryCode(User $user, string $recoveryCode): bool
    {
        $codes = $user->two_factor_recovery_codes ?? [];
        $index = array_search(trim($recoveryCode), $codes, true);

        if ($recoveryCode === '' || $index === false) {
            return false;
        }

        unset($codes[$index]);
        $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

        return true;
    }
}
