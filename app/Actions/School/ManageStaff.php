<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Enums\MemberSource;
use App\Enums\StaffScopeType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Portal\StaffScope;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * School staff (school portal · /school/staff): who has an account, their role and scope.
 * Permissions are never granted here (roles page). Security rules, enforced here and not only
 * in the app:
 *
 * - The principal (school admin) is made and managed by the Kalemon team only
 *   (STAFF_MANAGED_BY_PLATFORM): never created, edited, disabled or deleted from the portal.
 * - No escalation (ROLE_ESCALATION): nobody gives a role above their own or manages someone
 *   above them.
 * - Nobody disables, deletes or changes the role of themselves (CANNOT_ACT_ON_SELF).
 * - The school always keeps one active account with all permissions (LAST_FULL_PERMISSIONS).
 * - Staff seats are set by the Kalemon team (SEATS_EXCEEDED).
 *
 * Every change is in the school's audit log with before / after values.
 */
class ManageStaff
{
    /**
     * @param  array{full_name: string, email: string, password: string, role: InstitutionRole, scope_type?: StaffScopeType, scope_values?: list<int|string>}  $data
     */
    public function create(Institution $school, array $data, InstitutionMember $actor, MemberSource $source = MemberSource::Manual): InstitutionMember
    {
        $this->ensureAssignable($data['role'], $actor);
        $this->ensureSeats($school, 1);

        return DB::transaction(function () use ($school, $data, $source): InstitutionMember {
            $user = User::query()->create([
                'type' => UserType::School,
                'name' => $data['full_name'],
                'gender' => $data['gender'] ?? null,
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $member = $school->members()->create([
                'user_id' => $user->id,
                'role' => $data['role'],
                'status' => UserStatus::Active,
                'source' => $source,
                'scope_type' => $data['scope_type'] ?? StaffScopeType::WholeSchool,
                'scope_values' => $data['scope_values'] ?? [],
                'has_all_permissions' => false,
                'delegated_permissions' => [],
            ]);

            Audit::record('school.staff_created', AuditCategory::Access, $member, $user->name, [
                'email' => $user->email,
                'role' => $member->role->staffValue(),
                'scope' => StaffScope::present($member),
                'source' => $source->value,
            ], $school->id);

            return $member;
        });
    }

    /**
     * Partial change of name, email, password, role and scope.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(InstitutionMember $member, array $data, InstitutionMember $actor, Institution $school): InstitutionMember
    {
        $this->ensureManageable($member, $actor);

        if (isset($data['role']) && $data['role'] !== $member->role) {
            if ($member->is($actor)) {
                throw BusinessRuleException::make('CANNOT_ACT_ON_SELF', 409);
            }
            $this->ensureAssignable($data['role'], $actor);
        }

        return DB::transaction(function () use ($member, $data, $school): InstitutionMember {
            $user = $member->user;
            $before = $this->snapshot($member);

            if (array_key_exists('full_name', $data)) {
                $user->name = $data['full_name'];
            }
            if (array_key_exists('gender', $data)) {
                $user->gender = $data['gender'];
            }
            if (array_key_exists('email', $data)) {
                $user->email = strtolower($data['email']);
            }
            $accountChanged = array_keys($user->getDirty());
            if (filled($data['password'] ?? null)) {
                $user->password = $data['password'];
                $accountChanged[] = 'password';
            }
            $user->save();

            $member->fill(array_intersect_key($data, array_flip(['role', 'scope_type', 'scope_values'])));
            $member->save();
            $after = $this->snapshot($member->refresh());

            foreach (['role' => 'school.staff_role_changed', 'scope' => 'school.staff_scope_changed'] as $key => $action) {
                if ($before[$key] !== $after[$key]) {
                    Audit::record($action, AuditCategory::Access, $member, $user->name, ['before' => $before[$key], 'after' => $after[$key]], $school->id);
                }
            }

            if ($accountChanged !== []) {
                Audit::record('school.staff_updated', AuditCategory::Access, $member, $user->name, ['changed' => $accountChanged], $school->id);
            }

            return $member;
        });
    }

    /**
     * @param  array{0: StaffScopeType, 1: list<int|string>}  $scope
     */
    public function changeScope(InstitutionMember $member, array $scope, InstitutionMember $actor, Institution $school): InstitutionMember
    {
        return $this->update($member, ['scope_type' => $scope[0], 'scope_values' => $scope[1]], $actor, $school);
    }

    public function disable(InstitutionMember $member, InstitutionMember $actor, Institution $school): InstitutionMember
    {
        $this->ensureManageable($member, $actor, notSelf: true);
        $this->ensureNotLastFullPermissions($member);

        if ($member->status === UserStatus::Suspended) {
            return $member;
        }

        return DB::transaction(function () use ($member, $school): InstitutionMember {
            $member->update(['status' => UserStatus::Suspended]);
            $this->logOutIfNoStaffLeft($member);
            Audit::record('school.staff_disabled', AuditCategory::Access, $member, $member->user->name, [
                'role' => $member->role->staffValue(),
            ], $school->id);

            return $member;
        });
    }

    public function enable(InstitutionMember $member, InstitutionMember $actor, Institution $school): InstitutionMember
    {
        $this->ensureManageable($member, $actor, notSelf: true);

        if ($member->status !== UserStatus::Suspended) {
            return $member;
        }

        $this->ensureSeats($school, 1);

        return DB::transaction(function () use ($member, $school): InstitutionMember {
            $member->update(['status' => UserStatus::Active]);
            Audit::record('school.staff_enabled', AuditCategory::Access, $member, $member->user->name, [
                'role' => $member->role->staffValue(),
            ], $school->id);

            return $member;
        });
    }

    /**
     * Only an account added by mistake, before its first login (STAFF_HAS_LOGGED_IN: disable it).
     */
    public function delete(InstitutionMember $member, InstitutionMember $actor, Institution $school): void
    {
        $this->ensureManageable($member, $actor, notSelf: true);
        $this->ensureNotLastFullPermissions($member);

        if ($member->user?->last_active_at !== null) {
            throw BusinessRuleException::make('STAFF_HAS_LOGGED_IN', 409, ['suggested_action' => 'disable']);
        }

        DB::transaction(function () use ($member, $school): void {
            $user = $member->user;
            Audit::record('school.staff_deleted', AuditCategory::Access, null, $user->name, [
                'email' => $user->email,
                'role' => $member->role->staffValue(),
            ], $school->id);

            Invitation::query()->whereMorphedTo('invitable', $member)->delete();
            $member->delete();

            if (! $user->institutionMemberships()->exists()) {
                $user->tokens()->delete();
                $user->delete();
            }
        });
    }

    /**
     * Throws when the actor may not touch this account at all.
     */
    public function ensureManageable(InstitutionMember $member, InstitutionMember $actor, bool $notSelf = false): void
    {
        if ($member->role === InstitutionRole::SchoolAdmin || $member->source === MemberSource::PlatformPanel) {
            throw BusinessRuleException::make('STAFF_MANAGED_BY_PLATFORM', 403);
        }

        if ($notSelf && $member->is($actor)) {
            throw BusinessRuleException::make('CANNOT_ACT_ON_SELF', 409);
        }

        if ($member->role->rank() > $actor->role->rank()) {
            throw BusinessRuleException::make('ROLE_ESCALATION', 403);
        }
    }

    public function ensureAssignable(InstitutionRole $role, InstitutionMember $actor): void
    {
        if (! in_array($role, InstitutionRole::assignableStaff(), true)) {
            throw BusinessRuleException::make('STAFF_MANAGED_BY_PLATFORM', 403);
        }

        if ($role->rank() > $actor->role->rank()) {
            throw BusinessRuleException::make('ROLE_ESCALATION', 403);
        }
    }

    public function ensureSeats(Institution $school, int $adding): void
    {
        $used = $school->usedStaffSeats();

        if ($used + $adding > $school->staff_seats) {
            throw BusinessRuleException::make('SEATS_EXCEEDED', 409, ['type' => 'staff', 'seats' => $school->staff_seats, 'used' => $used]);
        }
    }

    private function ensureNotLastFullPermissions(InstitutionMember $member): void
    {
        if (! $member->has_all_permissions) {
            return;
        }

        $others = InstitutionMember::query()
            ->where('institution_id', $member->institution_id)
            ->whereKeyNot($member->id)
            ->where('role', '!=', InstitutionRole::Teacher)
            ->where('has_all_permissions', true)
            ->where('status', UserStatus::Active)
            ->exists();

        if (! $others) {
            throw BusinessRuleException::make('LAST_FULL_PERMISSIONS', 409);
        }
    }

    private function logOutIfNoStaffLeft(InstitutionMember $member): void
    {
        $stillStaff = $member->user->institutionMemberships()
            ->whereIn('role', InstitutionRole::assignableStaff())
            ->where('status', UserStatus::Active)
            ->exists();

        if (! $stillStaff) {
            $member->user->tokens()->get()
                ->filter(fn ($token): bool => in_array('portal:staff', $token->abilities ?? [], true))
                ->each->delete();
        }
    }

    /**
     * @return array{role: string, scope: array<string, mixed>}
     */
    private function snapshot(InstitutionMember $member): array
    {
        return ['role' => $member->role->staffValue(), 'scope' => StaffScope::present($member)];
    }
}
