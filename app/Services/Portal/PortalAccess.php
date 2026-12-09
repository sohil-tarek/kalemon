<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\LearnerStatus;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\User;

/**
 * Who may use the school portal and as what. A school account may hold several roles (admin in
 * one school, teacher in another); guardians and students have one.
 *
 * Platform accounts are refused (USE_PLATFORM_LOGIN): they log in to the admin dashboard.
 */
class PortalAccess
{
    /**
     * Throws when the account may not use the portal now.
     */
    public function authorize(User $user): void
    {
        $this->roles($user);
    }

    /**
     * The roles the account may act as, with their context.
     *
     * @return list<array<string, mixed>>
     */
    public function roles(User $user): array
    {
        return match ($user->type) {
            UserType::Platform => throw BusinessRuleException::make('USE_PLATFORM_LOGIN', 403),
            UserType::School => $this->schoolRoles($user),
            UserType::Guardian => [$this->guardianRole($user)],
            UserType::Learner => [$this->studentRole($user)],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function schoolRoles(User $user): array
    {
        $memberships = $user->institutionMemberships()->with('institution:id,name,status')->orderBy('id')->get();
        $active = $memberships->filter(fn (InstitutionMember $member): bool => $member->status === UserStatus::Active);

        if ($active->isEmpty()) {
            throw BusinessRuleException::make('PORTAL_NO_ACCESS', 403);
        }

        $open = $active->filter(fn (InstitutionMember $member): bool => $member->institution->status !== InstitutionStatus::Suspended);

        if ($open->isEmpty()) {
            throw BusinessRuleException::make('SCHOOL_SUSPENDED', 403);
        }

        return $open->map(fn (InstitutionMember $member): array => [
            'role' => ($member->role === InstitutionRole::SchoolAdmin ? PortalRole::SchoolAdmin : PortalRole::Teacher)->value,
            'role_label' => ($member->role === InstitutionRole::SchoolAdmin ? PortalRole::SchoolAdmin : PortalRole::Teacher)->label(),
            'membership_id' => $member->id,
            'institution' => ['id' => $member->institution->id, 'name' => $member->institution->name],
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function guardianRole(User $user): array
    {
        $children = $user->guardedLearners()->with('institution:id,name')->orderBy('name')->get();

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
}
