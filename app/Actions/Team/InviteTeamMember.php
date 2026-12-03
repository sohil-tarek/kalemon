<?php

namespace App\Actions\Team;

use App\Enums\AuditCategory;
use App\Enums\InviteeType;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Creates an invited platform account and emails the invitation link ("دعوة عضو").
 */
class InviteTeamMember
{
    public function __construct(private InvitationService $invitations) {}

    public function handle(string $name, string $email, PlatformRole $role): User
    {
        return DB::transaction(function () use ($name, $email, $role): User {
            $member = User::query()->create([
                'type' => UserType::Platform,
                'name' => $name,
                'email' => $email,
                'platform_role' => $role,
                'status' => UserStatus::Invited,
            ]);

            $this->invitations->invite($email, InviteeType::PlatformUser, $member);

            Audit::record('team.member_invited', AuditCategory::Team, $member, $name, ['role' => $role->value]);

            return $member;
        });
    }
}
