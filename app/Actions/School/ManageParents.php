<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\GuardianLinkStatus;
use App\Enums\GuardianSource;
use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\LearnerGuardian;
use App\Models\User;
use App\Notifications\VerifyGuardianEmail;
use App\Services\InvitationService;
use App\Services\Portal\ParentStatus;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Guardians on a school's parents list (school portal · /school/parents). One guardian may have
 * several children and one student several guardians (same rights). Audited: creation with the
 * acceptance of the platform terms, every link / unlink, disable, delete.
 */
class ManageParents
{
    public function __construct(private InvitationService $invitations) {}

    /**
     * A guardian account with a password set by the school, linked to one student. The guardian
     * confirms the email first (pending_email → linked).
     *
     * @param  array{full_name: string, email: string, password: string, student_id: int}  $data
     */
    public function create(Institution $school, array $data, GuardianSource $source = GuardianSource::Manual): InstitutionGuardian
    {
        $row = DB::transaction(function () use ($school, $data, $source): InstitutionGuardian {
            $user = User::query()->create([
                'type' => UserType::Guardian,
                'name' => $data['full_name'],
                'gender' => $data['gender'] ?? null,
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);

            $row = InstitutionGuardian::query()->create([
                'institution_id' => $school->id,
                'guardian_id' => $user->id,
                'source' => $source,
                'status' => InstitutionGuardian::ACTIVE,
                'created_by' => request()->user()?->getKey(),
            ]);

            Audit::record('school.parent_created', AuditCategory::Access, $user, $user->name, [
                'email' => $user->email,
                'source' => $source->value,
            ], $school->id);

            // Creating the account accepts the platform terms for the guardian of a minor: kept as evidence.
            Audit::record('school.parent_terms_accepted', AuditCategory::Access, $user, $user->name, [
                'terms_version' => config('kalemon.terms_version'),
                'student_id' => $data['student_id'],
            ], $school->id);

            $this->linkLearner($row, Learner::query()->findOrFail($data['student_id']), $school, 'school');

            return $row;
        });

        $row->guardian->notify(new VerifyGuardianEmail($school->name));

        return $row;
    }

    /**
     * Name, email (a new email has to be confirmed again) and password.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(InstitutionGuardian $row, array $data, Institution $school): InstitutionGuardian
    {
        $user = $row->guardian;
        $emailChanged = isset($data['email']) && strtolower($data['email']) !== $user->email;

        DB::transaction(function () use ($user, $data, $emailChanged, $school): void {
            if (array_key_exists('full_name', $data)) {
                $user->name = $data['full_name'];
            }
            if (array_key_exists('gender', $data)) {
                $user->gender = $data['gender'];
            }
            if ($emailChanged) {
                $user->email = strtolower($data['email']);
                $user->email_verified_at = null;
            }
            $changed = array_keys($user->getDirty());
            if (filled($data['password'] ?? null)) {
                $user->password = $data['password'];
                $changed[] = 'password';
            }
            $user->save();

            if ($changed !== []) {
                Audit::record('school.parent_updated', AuditCategory::Access, $user, $user->name, ['changed' => $changed], $school->id);
            }
        });

        if ($emailChanged && $user->status === UserStatus::Active) {
            $user->notify(new VerifyGuardianEmail($school->name));
        }

        return $row->refresh();
    }

    /**
     * Links a student. An invited guardian's new link waits as invited until they accept.
     */
    public function linkLearner(InstitutionGuardian $row, Learner $learner, Institution $school, string $via = 'school'): LearnerGuardian
    {
        $user = $row->guardian;
        $existing = LearnerGuardian::query()->where('learner_id', $learner->id)->where('guardian_id', $user->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $invited = $user->status === UserStatus::Invited;
        $link = LearnerGuardian::query()->updateOrCreate(
            ['learner_id' => $learner->id, 'contact' => $user->email],
            [
                'guardian_id' => $user->id,
                'contact_type' => 'email',
                'status' => $invited ? GuardianLinkStatus::Invited : GuardianLinkStatus::Linked,
                'linked_at' => $invited ? null : now(),
            ],
        );

        Audit::record('school.parent_linked', AuditCategory::Access, $learner, $learner->name, [
            'guardian_id' => $user->id,
            'guardian' => $user->name ?? $user->email,
            'via' => $via,
        ], $school->id);

        return $link;
    }

    public function unlinkLearner(InstitutionGuardian $row, Learner $learner, Institution $school): void
    {
        $user = $row->guardian;

        DB::transaction(function () use ($user, $learner, $school): void {
            $removed = LearnerGuardian::query()->where('learner_id', $learner->id)->where('guardian_id', $user->id)->delete();

            if ($learner->guardian_id === $user->id) {
                $learner->update(['guardian_id' => null]);
                $removed++;
            }

            if ($removed === 0) {
                throw BusinessRuleException::make('PARENT_NOT_LINKED', 404);
            }

            Audit::record('school.parent_unlinked', AuditCategory::Access, $learner, $learner->name, [
                'guardian_id' => $user->id,
                'guardian' => $user->name ?? $user->email,
            ], $school->id);
        });
    }

    /**
     * Cuts the guardian off this school's students at once (other schools are not touched).
     */
    public function disable(InstitutionGuardian $row, Institution $school): InstitutionGuardian
    {
        if ($row->status === InstitutionGuardian::DISABLED) {
            return $row;
        }

        DB::transaction(function () use ($row, $school): void {
            $row->update(['status' => InstitutionGuardian::DISABLED]);
            $this->logOutIfNothingLeft($row->guardian);
            Audit::record('school.parent_disabled', AuditCategory::Access, $row->guardian, $row->guardian->name, [], $school->id);
        });

        return $row;
    }

    public function enable(InstitutionGuardian $row, Institution $school): InstitutionGuardian
    {
        if ($row->status === InstitutionGuardian::ACTIVE) {
            return $row;
        }

        DB::transaction(function () use ($row, $school): void {
            $row->update(['status' => InstitutionGuardian::ACTIVE]);
            Audit::record('school.parent_enabled', AuditCategory::Access, $row->guardian, $row->guardian->name, [], $school->id);
        });

        return $row;
    }

    /**
     * Only an account added by mistake: no children here (PARENT_HAS_CHILDREN — unlink them first)
     * and no activity (PARENT_HAS_ACTIVITY: has ever logged in — disable instead).
     */
    public function delete(InstitutionGuardian $row, Institution $school): void
    {
        $user = $row->guardian;

        if ($this->childrenCount($row, $school) > 0) {
            throw BusinessRuleException::make('PARENT_HAS_CHILDREN', 409, ['suggested_action' => 'unlink']);
        }

        if (self::hasActivity($user)) {
            throw BusinessRuleException::make('PARENT_HAS_ACTIVITY', 409, ['suggested_action' => 'disable']);
        }

        DB::transaction(function () use ($row, $user, $school): void {
            Audit::record('school.parent_deleted', AuditCategory::Access, null, $user->name ?? $user->email, ['email' => $user->email], $school->id);
            $row->delete();
            $this->deleteUserIfUnused($user);
        });
    }

    /**
     * invite_sent → a fresh invitation; pending_email → a new confirmation email.
     */
    public function resendInvite(InstitutionGuardian $row, Institution $school): void
    {
        $status = ParentStatus::of($row->guardian, $row);

        if (! in_array($status, ['invite_sent', 'pending_email'], true)) {
            throw BusinessRuleException::make($status === 'disabled' ? 'PARENT_DISABLED' : 'PARENT_ALREADY_LINKED', 409);
        }

        $user = $row->guardian;

        if ($status === 'pending_email') {
            $user->notify(new VerifyGuardianEmail($school->name));
        } else {
            $invitation = Invitation::query()
                ->where('email', $user->email)
                ->where('invitee_type', InviteeType::Guardian)
                ->whereIn('status', [InvitationStatus::Pending, InvitationStatus::Expired])
                ->latest('id')
                ->first();

            if ($invitation !== null) {
                $this->invitations->resend($invitation);
            } else {
                $link = LearnerGuardian::query()->where('guardian_id', $user->id)->latest('id')->first();
                $this->invitations->invite($user->email, InviteeType::Guardian, $link, $school);
            }
        }

        Audit::record('school.parent_invite_resent', AuditCategory::Access, $user, $user->name ?? $user->email, ['status' => $status], $school->id);
    }

    /**
     * Cancels an invitation that was never accepted: the invitation, the waiting links to this
     * school's students and the guardian's place on the list go.
     */
    public function revokeInvite(InstitutionGuardian $row, Institution $school): void
    {
        $user = $row->guardian;

        if (ParentStatus::of($user, $row) !== 'invite_sent') {
            throw BusinessRuleException::make('PARENT_NOT_INVITED', 409);
        }

        DB::transaction(function () use ($row, $user, $school): void {
            Invitation::query()->where('email', $user->email)->where('status', InvitationStatus::Pending)->update(['status' => InvitationStatus::Revoked]);
            LearnerGuardian::query()
                ->where('guardian_id', $user->id)
                ->whereIn('learner_id', Learner::query()->where('institution_id', $school->id)->select('id'))
                ->delete();

            Audit::record('school.parent_invite_revoked', AuditCategory::Access, null, $user->email, ['guardian_id' => $user->id], $school->id);
            $row->delete();
            $this->deleteUserIfUnused($user);
        });
    }

    public function childrenCount(InstitutionGuardian $row, Institution $school): int
    {
        return LearnerGuardian::query()
            ->where('guardian_id', $row->guardian_id)
            ->whereIn('learner_id', Learner::query()->where('institution_id', $school->id)->select('id'))
            ->count()
            + Learner::query()->where('institution_id', $school->id)->where('guardian_id', $row->guardian_id)->count();
    }

    /**
     * «عنده نشاط»: the guardian has logged in at least once (every guardian action needs a login).
     */
    public static function hasActivity(User $user): bool
    {
        return $user->last_active_at !== null;
    }

    private function deleteUserIfUnused(User $user): void
    {
        $used = $user->guardianSchools()->exists()
            || LearnerGuardian::query()->where('guardian_id', $user->id)->exists()
            || $user->guardedLearners()->exists()
            || $user->last_active_at !== null;

        if (! $used) {
            Invitation::query()->where('email', $user->email)->delete();
            $user->tokens()->delete();
            $user->delete();
        }
    }

    private function logOutIfNothingLeft(User $user): void
    {
        $stillActive = $user->guardianSchools()->where('status', InstitutionGuardian::ACTIVE)->exists()
            || $user->guardedLearners()->exists();

        if (! $stillActive) {
            $user->tokens()->get()
                ->filter(fn ($token): bool => in_array('portal:guardian', $token->abilities ?? [], true))
                ->each->delete();
        }
    }
}
