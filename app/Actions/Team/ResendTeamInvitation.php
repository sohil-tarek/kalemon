<?php

namespace App\Actions\Team;

use App\Enums\AuditCategory;
use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Models\Invitation;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Sends a fresh invitation link to a member who has not accepted yet ("إعادة إرسال الدعوة").
 */
class ResendTeamInvitation
{
    public function __construct(private InvitationService $invitations) {}

    public function handle(User $member): Invitation
    {
        return DB::transaction(function () use ($member): Invitation {
            $invitation = Invitation::query()
                ->whereMorphedTo('invitable', $member)
                ->whereIn('status', [InvitationStatus::Pending, InvitationStatus::Expired, InvitationStatus::Revoked])
                ->latest('id')
                ->first();

            $invitation = $invitation !== null
                ? $this->invitations->resend($invitation)
                : $this->invitations->invite($member->email, InviteeType::PlatformUser, $member);

            Audit::record('team.invitation_resent', AuditCategory::Team, $member, $member->name, ['resent_count' => $invitation->resent_count]);

            return $invitation;
        });
    }
}
