<?php

namespace App\Actions\Auth;

use App\Enums\TokenAudience;
use App\Models\User;
use App\Services\Reports\ActivityRecorder;

/**
 * Creates a Sanctum token limited to the user's audience (platform, school or learner).
 * School-portal tokens also carry the role chosen at login, e.g. `portal:teacher`.
 */
class IssueAccessToken
{
    /**
     * @param  list<string>  $extraAbilities
     */
    public function handle(User $user, string $deviceName, array $extraAbilities = []): string
    {
        $user->forceFill(['last_active_at' => now()])->saveQuietly();
        app(ActivityRecorder::class)->record($user);

        return $user->createToken($deviceName, [TokenAudience::forUserType($user->type)->value, ...$extraAbilities])->plainTextToken;
    }
}
