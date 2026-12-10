<?php

namespace App\Actions\Auth;

use App\Enums\AuditCategory;
use App\Enums\GuardianLinkStatus;
use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\LearnerGuardian;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Activates an invited account: sets the password, activates the membership / learner
 * the invitation points to, and logs the user in.
 */
class AcceptInvitation
{
    public function __construct(
        private InvitationService $invitations,
        private IssueAccessToken $issueAccessToken,
    ) {}

    /**
     * @param  list<string>  $extraAbilities  added to the token (the portal role)
     * @return array{user: User, token: string}
     */
    public function handle(string $token, string $password, ?string $name, string $deviceName, array $extraAbilities = []): array
    {
        $invitation = $this->invitations->findUsable($token);

        $user = DB::transaction(function () use ($invitation, $password, $name): User {
            $user = $this->userFor($invitation);

            $user->forceFill([
                'password' => $password,
                'name' => $name ?? $user->name,
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
            ])->save();

            $invitable = $invitation->invitable;

            if ($invitable instanceof InstitutionMember) {
                $invitable->update(['status' => UserStatus::Active]);
            }

            if ($invitable instanceof Learner) {
                $invitable->update(['status' => LearnerStatus::Active]);
            }

            if ($invitable instanceof LearnerGuardian || $invitation->invitee_type === InviteeType::Guardian) {
                // Every waiting link of this guardian (one per child) is confirmed by accepting.
                LearnerGuardian::query()
                    ->where(fn ($q) => $q->where('guardian_id', $user->id)->orWhere('contact', $user->email))
                    ->where('status', GuardianLinkStatus::Invited)
                    ->update(['status' => GuardianLinkStatus::Linked, 'guardian_id' => $user->id, 'linked_at' => now()]);
            }

            $invitation->forceFill(['status' => InvitationStatus::Accepted, 'accepted_at' => now()])->save();

            Audit::record('invitation.accepted', $this->categoryFor($invitation), $invitation, $invitation->email, [
                'invitee_type' => $invitation->invitee_type->value,
            ]);

            return $user;
        });

        return ['user' => $user, 'token' => $this->issueAccessToken->handle($user, $deviceName, $extraAbilities)];
    }

    private function userFor(Invitation $invitation): User
    {
        $invitable = $invitation->invitable;

        $user = match (true) {
            $invitable instanceof User => $invitable,
            $invitable instanceof InstitutionMember => $invitable->user,
            $invitable instanceof Learner => $invitable->user ?? $invitable->guardian,
            $invitable instanceof LearnerGuardian => $invitable->guardian,
            default => User::query()->where('email', $invitation->email)->first(),
        };

        return $user ?? throw new ModelNotFoundException;
    }

    private function categoryFor(Invitation $invitation): AuditCategory
    {
        return match ($invitation->invitee_type) {
            InviteeType::PlatformUser => AuditCategory::Team,
            InviteeType::SchoolAdmin, InviteeType::Teacher => AuditCategory::Institutions,
            InviteeType::Learner, InviteeType::Guardian => AuditCategory::Access,
        };
    }
}
