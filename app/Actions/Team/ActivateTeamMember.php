<?php

namespace App\Actions\Team;

use App\Enums\AuditCategory;
use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Lifts a suspension. Someone who never accepted their invitation goes back to "invited".
 */
class ActivateTeamMember
{
    public function handle(User $member): User
    {
        return DB::transaction(function () use ($member): User {
            $member->update(['status' => $member->password === null ? UserStatus::Invited : UserStatus::Active]);

            Audit::record('team.member_activated', AuditCategory::Team, $member, $member->name);

            return $member;
        });
    }
}
