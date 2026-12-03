<?php

namespace App\Actions\Team\Concerns;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\User;

/**
 * Two safety rules for team changes: you cannot change or suspend your own account here,
 * and the platform must always keep at least one active owner.
 */
trait GuardsOwnership
{
    protected function ensureNotSelf(User $member): void
    {
        if (request()->user()?->is($member)) {
            throw BusinessRuleException::make('CANNOT_CHANGE_OWN_ACCOUNT');
        }
    }

    protected function ensureAnotherActiveOwnerRemains(User $member): void
    {
        if ($member->platform_role !== PlatformRole::Owner || $member->status !== UserStatus::Active) {
            return;
        }

        $otherOwners = User::query()
            ->where('type', UserType::Platform)
            ->where('platform_role', PlatformRole::Owner)
            ->where('status', UserStatus::Active)
            ->whereKeyNot($member->getKey())
            ->exists();

        if (! $otherOwners) {
            throw BusinessRuleException::make('LAST_OWNER');
        }
    }
}
