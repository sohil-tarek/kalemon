<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Sends a fresh invitation link to a school admin who has not accepted yet.
 */
class ResendSchoolAdminInvitation
{
    public function __construct(private InvitationService $invitations) {}

    public function handle(InstitutionMember $admin): Invitation
    {
        return DB::transaction(function () use ($admin): Invitation {
            $invitation = Invitation::query()
                ->whereMorphedTo('invitable', $admin)
                ->whereIn('status', [InvitationStatus::Pending, InvitationStatus::Expired, InvitationStatus::Revoked])
                ->latest('id')
                ->first();

            $invitation = $invitation !== null
                ? $this->invitations->resend($invitation)
                : $this->invitations->invite($admin->user->email, InviteeType::SchoolAdmin, $admin, $admin->institution);

            Audit::record('institution.admin_invitation_resent', AuditCategory::Institutions, $admin->institution, $admin->institution->name, [
                'admin_email' => $admin->user->email,
            ]);

            return $invitation;
        });
    }
}
