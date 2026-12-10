<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Services\Reports\ActivityRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks suspended accounts and records when the user was last active
 * (at most once every 5 minutes, to keep writes cheap).
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if ($user->status !== UserStatus::Active) {
            $user->tokens()->delete();

            throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403);
        }

        if ($user->last_active_at === null || $user->last_active_at->lt(now()->subMinutes(5))) {
            $user->forceFill(['last_active_at' => now()])->saveQuietly();
            app(ActivityRecorder::class)->record($user);
        }

        return $next($request);
    }
}
