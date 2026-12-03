<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Models\Invitation;
use App\Models\Learner;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Re-sends the invitation to the adult learner, or to the child's guardian.
 */
class ResendLearnerInvitation
{
    public function __construct(private InvitationService $invitations) {}

    public function handle(Learner $learner): Invitation
    {
        return DB::transaction(function () use ($learner): Invitation {
            $invitation = Invitation::query()
                ->whereMorphedTo('invitable', $learner)
                ->whereIn('status', [InvitationStatus::Pending, InvitationStatus::Expired, InvitationStatus::Revoked])
                ->latest('id')
                ->first();

            $email = ($learner->user ?? $learner->guardian)->email;

            $invitation = $invitation !== null
                ? $this->invitations->resend($invitation)
                : $this->invitations->invite($email, $learner->is_adult ? InviteeType::Learner : InviteeType::Guardian, $learner);

            Audit::record('learner.invitation_resent', AuditCategory::Access, $learner, $learner->name, ['email' => $email]);

            return $invitation;
        });
    }
}
