<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\LearnerStatus;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\InstitutionGuardian;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\User;

/**
 * Who may use the school portal and as what. The login finds the role from the account
 * (defaultRole); an app may also send one, which the account must hold (ROLE_MISMATCH). The token
 * then carries that role (`portal:<role>`), so later requests need only the token.
 *
 * A school account may hold its role in several schools, so `roles` can have several entries.
 * Platform accounts are refused (USE_PLATFORM_LOGIN): they log in to the admin dashboard.
 */
class PortalAccess
{
    /**
     * Throws when the account may not use the portal as this role now.
     */
    public function authorize(User $user, PortalRole $role): void
    {
        $this->roles($user, $role);
    }

    /**
     * The role an account logs in as when the app does not send one: guardian and student
     * accounts have one; a school account is school_admin if it is an admin in an open school,
     * otherwise teacher. Platform accounts: USE_PLATFORM_LOGIN.
     */
    public function defaultRole(User $user): PortalRole
    {
        return match ($user->type) {
            UserType::Platform => throw BusinessRuleException::make('USE_PLATFORM_LOGIN', 403),
            UserType::Guardian => PortalRole::Guardian,
            UserType::Learner => PortalRole::Student,
            UserType::School => match (true) {
                $this->usable($user, [InstitutionRole::SchoolAdmin]) => PortalRole::SchoolAdmin,
                $this->usable($user, InstitutionRole::assignableStaff()) => PortalRole::Staff,
                $user->institutionMemberships()->where('role', InstitutionRole::Teacher)->exists() => PortalRole::Teacher,
                $user->institutionMemberships()->whereIn('role', InstitutionRole::assignableStaff())->exists() => PortalRole::Staff,
                default => PortalRole::SchoolAdmin,
            },
        };
    }

    /**
     * @param  list<InstitutionRole>  $roles
     */
    private function usable(User $user, array $roles): bool
    {
        return $user->institutionMemberships()
            ->whereIn('role', $roles)
            ->where('status', UserStatus::Active)
            ->whereHas('institution', fn ($query) => $query->where('status', '!=', InstitutionStatus::Suspended))
            ->exists();
    }

    /**
     * The role the current token was issued for, or null for a token without one.
     */
    public function roleOfToken(User $user): ?PortalRole
    {
        if ($user->currentAccessToken() === null) {
            return null;
        }

        foreach (PortalRole::cases() as $role) {
            if ($user->tokenCan($role->ability())) {
                return $role;
            }
        }

        return null;
    }

    /**
     * The entries of this role (one per school for school roles), with their context.
     *
     * @return list<array<string, mixed>>
     */
    public function roles(User $user, PortalRole $role): array
    {
        if ($user->type === UserType::Platform) {
            throw BusinessRuleException::make('USE_PLATFORM_LOGIN', 403);
        }

        if ($user->type !== $role->userType()) {
            throw $this->mismatch($role);
        }

        return match ($role) {
            PortalRole::SchoolAdmin => $this->schoolRoles($user, [InstitutionRole::SchoolAdmin], $role),
            PortalRole::Staff => $this->schoolRoles($user, InstitutionRole::assignableStaff(), $role),
            PortalRole::Teacher => $this->schoolRoles($user, [InstitutionRole::Teacher], $role),
            PortalRole::Guardian => [$this->guardianRole($user)],
            PortalRole::Student => [$this->studentRole($user)],
        };
    }

    /**
     * @param  list<InstitutionRole>  $institutionRoles
     * @return list<array<string, mixed>>
     */
    private function schoolRoles(User $user, array $institutionRoles, PortalRole $role): array
    {
        $memberships = $user->institutionMemberships()
            ->whereIn('role', $institutionRoles)
            ->with('institution:id,name,status')
            ->orderBy('id')
            ->get();

        if ($memberships->isEmpty()) {
            throw $this->mismatch($role);
        }

        $active = $memberships->filter(fn (InstitutionMember $member): bool => $member->status === UserStatus::Active);

        if ($active->isEmpty()) {
            throw BusinessRuleException::make('PORTAL_NO_ACCESS', 403);
        }

        $open = $active->filter(fn (InstitutionMember $member): bool => $member->institution->status !== InstitutionStatus::Suspended);

        if ($open->isEmpty()) {
            throw BusinessRuleException::make('SCHOOL_SUSPENDED', 403);
        }

        return $open->map(fn (InstitutionMember $member): array => array_filter([
            'role' => $role->value,
            'role_label' => $role->label(),
            'membership_id' => $member->id,
            'institution' => ['id' => $member->institution->id, 'name' => $member->institution->name],
            'staff_role' => $role === PortalRole::Teacher ? null : $member->role->staffValue(),
            'staff_role_label' => $role === PortalRole::Teacher ? null : $member->role->label(),
            'permissions' => $role === PortalRole::Teacher ? null : app(SchoolPermissions::class)->effective($member),
        ], fn (mixed $value): bool => $value !== null))->values()->all();
    }

    /**
     * Ids of the children a guardian follows now (own + linked, minus schools that disabled them).
     *
     * @return list<int>
     */
    public function guardianChildIds(User $user): array
    {
        $disabled = $user->guardianSchools()->where('status', InstitutionGuardian::DISABLED)->pluck('institution_id')->all();

        $ids = $user->guardedLearners()->pluck('id')->merge($user->linkedLearners()->pluck('learners.id'))->unique()->all();

        return Learner::query()->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('institution_id')->orWhereNotIn('institution_id', $disabled ?: [0]))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function guardianRole(User $user): array
    {
        $schools = $user->guardianSchools()->get();

        // A guardian added by a school confirms the email before seeing any child's data.
        if ($schools->isNotEmpty() && $user->email_verified_at === null) {
            throw BusinessRuleException::make('EMAIL_NOT_VERIFIED', 403, ['email' => $user->email]);
        }

        $disabledSchools = $schools->where('status', InstitutionGuardian::DISABLED)->pluck('institution_id')->all();
        $children = $user->guardedLearners()->with('institution:id,name')->get()
            ->merge($user->linkedLearners()->with('institution:id,name')->get())
            ->unique('id')
            ->reject(fn (Learner $learner): bool => in_array($learner->institution_id, $disabledSchools, true))
            ->sortBy('name')
            ->values();

        if ($children->isEmpty() && $disabledSchools !== [] && $schools->where('status', InstitutionGuardian::ACTIVE)->isEmpty() && ! $user->guardedLearners()->exists()) {
            throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403);
        }

        return [
            'role' => PortalRole::Guardian->value,
            'role_label' => PortalRole::Guardian->label(),
            'children' => $children->map(fn (Learner $learner): array => [
                'learner_id' => $learner->id,
                'name' => $learner->name,
                'status' => $learner->status->value,
                'institution' => $learner->institution === null ? null : ['id' => $learner->institution->id, 'name' => $learner->institution->name],
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function studentRole(User $user): array
    {
        $learner = $user->learner()->with('institution:id,name,status')->first()
            ?? throw BusinessRuleException::make('PORTAL_NO_ACCESS', 403);

        if ($learner->status === LearnerStatus::Suspended) {
            throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403);
        }

        if ($learner->institution?->status === InstitutionStatus::Suspended) {
            throw BusinessRuleException::make('SCHOOL_SUSPENDED', 403);
        }

        return [
            'role' => PortalRole::Student->value,
            'role_label' => PortalRole::Student->label(),
            'learner_id' => $learner->id,
            'institution' => $learner->institution === null ? null : ['id' => $learner->institution->id, 'name' => $learner->institution->name],
        ];
    }

    private function mismatch(PortalRole $role): BusinessRuleException
    {
        return BusinessRuleException::make('ROLE_MISMATCH', 403, ['role' => $role->value], ['role' => $role->label()]);
    }
}
