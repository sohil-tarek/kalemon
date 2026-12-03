<?php

namespace App\Actions\Team;

use App\Actions\Team\Concerns\GuardsOwnership;
use App\Enums\AuditCategory;
use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Suspends a team member ("إيقاف") and logs them out everywhere.
 */
class SuspendTeamMember
{
    use GuardsOwnership;

    public function handle(User $member): User
    {
        $this->ensureNotSelf($member);
        $this->ensureAnotherActiveOwnerRemains($member);

        return DB::transaction(function () use ($member): User {
            $previous = $member->status;

            $member->update(['status' => UserStatus::Suspended]);
            $member->tokens()->delete();

            Audit::record('team.member_suspended', AuditCategory::Team, $member, $member->name, ['previous_status' => $previous->value]);

            return $member;
        });
    }
}
