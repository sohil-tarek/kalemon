<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Enums\InviteeType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Creates an invited school-admin account for an institution and emails the link.
 * The admin must turn on 2FA at first login (rule 13).
 */
class InviteSchoolAdmin
{
    public function __construct(private InvitationService $invitations) {}

    public function handle(Institution $institution, string $name, string $email): InstitutionMember
    {
        return DB::transaction(function () use ($institution, $name, $email): InstitutionMember {
            $user = User::query()->create([
                'type' => UserType::School,
                'name' => $name,
                'email' => $email,
                'status' => UserStatus::Invited,
            ]);

            $member = $institution->members()->create([
                'user_id' => $user->id,
                'role' => InstitutionRole::SchoolAdmin,
                'status' => UserStatus::Invited,
            ]);

            $this->invitations->invite($email, InviteeType::SchoolAdmin, $member, $institution);

            Audit::record('institution.admin_invited', AuditCategory::Institutions, $institution, $institution->name, [
                'admin_email' => $email,
            ]);

            return $member;
        });
    }
}
