<?php

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

/**
 * Checks email + password. Returns a token, or a short-lived 2FA challenge when 2FA is on.
 */
class AttemptLogin
{
    public function __construct(private IssueAccessToken $issueAccessToken) {}

    /**
     * @param  (Closure(User): (list<string>|null))|null  $authorize  extra check before any token or challenge is
     *                                                                given; may return more token abilities
     *                                                                (the school portal refuses platform accounts)
     * @param  bool  $twoFactor  false for the school portal, which has no 2FA step
     * @param  list<string>  $extraAbilities  added to the token (the portal role)
     * @return array{user: User, token: string|null, challenge_token: string|null}
     */
    public function handle(string $email, string $password, string $deviceName, ?Closure $authorize = null, bool $twoFactor = true, array $extraAbilities = []): array
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null || $user->password === null || ! Hash::check($password, $user->password)) {
            throw BusinessRuleException::make('INVALID_CREDENTIALS', 422);
        }

        match ($user->status) {
            UserStatus::Suspended => throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403),
            UserStatus::Invited => throw BusinessRuleException::make('ACCOUNT_NOT_ACTIVATED', 403),
            UserStatus::Active => null,
        };

        if ($authorize !== null) {
            $extraAbilities = [...$extraAbilities, ...($authorize($user) ?? [])];
        }

        if ($twoFactor && $user->hasTwoFactorEnabled()) {
            return ['user' => $user, 'token' => null, 'challenge_token' => $this->challengeFor($user)];
        }

        return ['user' => $user, 'token' => $this->issueAccessToken->handle($user, $deviceName, $extraAbilities), 'challenge_token' => null];
    }

    private function challengeFor(User $user): string
    {
        return Crypt::encryptString(json_encode([
            'user_id' => $user->id,
            'expires_at' => now()->addMinutes(config('kalemon.two_factor_challenge_minutes'))->timestamp,
        ], JSON_THROW_ON_ERROR));
    }
}
