<?php

namespace App\Actions\Auth;

use App\Enums\TokenAudience;
use App\Models\User;

/**
 * Creates a Sanctum token limited to the user's audience (platform, school or learner).
 */
class IssueAccessToken
{
    public function handle(User $user, string $deviceName): string
    {
        $user->forceFill(['last_active_at' => now()])->saveQuietly();

        return $user->createToken($deviceName, [TokenAudience::forUserType($user->type)->value])->plainTextToken;
    }
}
