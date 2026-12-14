<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Enums\StaffScopeType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Services\Portal\Roles\RolesCatalog;
use App\Services\Portal\StaffScope;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Assign, edit or remove the one role a staff member holds (الأدوار والتفويض).
 * The school director is the only caller; the controller checks `roles.assign`.
 */
class AssignStaffRole
{
    /**
     * @param  array{roleKey: string, scope: array{type?: string, targetIds?: list<string>}, permissionKeys: list<string>}  $data
     */
    public function assign(Institution $school, InstitutionMember $member, array $data, InstitutionMember $actor): InstitutionMember
    {
        $apiKey = $data['roleKey'];
        $this->guardManaged($apiKey, $member);

        $role = RolesCatalog::institutionRole($apiKey);
        if ($role === null || ! RolesCatalog::assignable($apiKey)) {
            throw BusinessRuleException::make('ROLE_MANAGED_BY_PLATFORM', 409);
        }

        [$scopeType, $scopeValues] = $this->scope($school, $apiKey, $data['scope'] ?? []);
        $permissions = $this->permissions($apiKey, $data['permissionKeys'] ?? []);

        return DB::transaction(function () use ($school, $member, $actor, $role, $scopeType, $scopeValues, $permissions, $apiKey): InstitutionMember {
            $before = $this->snapshot($member, $school);
            $member->forceFill([
                'role' => $role,
                'scope_type' => $scopeType,
                'scope_values' => $scopeValues,
                'delegated_permissions' => $permissions,
                'has_all_permissions' => false,
            ])->save();

            Audit::record('school.roles_assigned', AuditCategory::Access, $member, $member->user?->name, [
                'actor_id' => $actor->user_id,
                'before' => $before,
                'after' => $this->snapshot($member, $school),
                'role' => $apiKey,
            ], $school->id);

            return $member->refresh();
        });
    }

    /**
     * @param  array{scope?: array{type?: string, targetIds?: list<string>}, permissionKeys?: list<string>}  $data
     */
    public function update(Institution $school, InstitutionMember $member, array $data, InstitutionMember $actor): InstitutionMember
    {
        $apiKey = RolesCatalog::apiKey($member->role);
        if ($member->role === InstitutionRole::None || $apiKey === null) {
            throw BusinessRuleException::make('ROLE_MISSING', 409);
        }
        $this->guardManaged($apiKey, $member);

        $scope = array_key_exists('scope', $data)
            ? $this->scope($school, $apiKey, $data['scope'] ?? [])
            : [$member->scope_type ?? StaffScopeType::WholeSchool, $member->scope_values ?? []];
        $permissions = array_key_exists('permissionKeys', $data)
            ? $this->permissions($apiKey, $data['permissionKeys'] ?? [])
            : array_column(RolesCatalog::presentPermissions($member->delegated_permissions ?? []), 'key');

        return DB::transaction(function () use ($school, $member, $actor, $scope, $permissions): InstitutionMember {
            $before = $this->snapshot($member, $school);
            $member->forceFill([
                'scope_type' => $scope[0],
                'scope_values' => $scope[1],
                'delegated_permissions' => $permissions,
            ])->save();

            Audit::record('school.roles_updated', AuditCategory::Access, $member, $member->user?->name, [
                'actor_id' => $actor->user_id,
                'before' => $before,
                'after' => $this->snapshot($member, $school),
            ], $school->id);

            return $member->refresh();
        });
    }

    public function remove(Institution $school, InstitutionMember $member, InstitutionMember $actor): InstitutionMember
    {
        $apiKey = RolesCatalog::apiKey($member->role);
        if ($apiKey !== null) {
            $this->guardManaged($apiKey, $member);
        }
        if ($member->role === InstitutionRole::None) {
            return $member;
        }

        return DB::transaction(function () use ($school, $member, $actor): InstitutionMember {
            $before = $this->snapshot($member, $school);
            $member->forceFill([
                'role' => InstitutionRole::None,
                'scope_type' => StaffScopeType::WholeSchool,
                'scope_values' => [],
                'delegated_permissions' => [],
                'has_all_permissions' => false,
            ])->save();

            Audit::record('school.roles_removed', AuditCategory::Access, $member, $member->user?->name, [
                'actor_id' => $actor->user_id,
                'before' => $before,
                'after' => $this->snapshot($member, $school),
            ], $school->id);

            return $member->refresh();
        });
    }

    private function guardManaged(string $apiKey, InstitutionMember $member): void
    {
        if (! RolesCatalog::assignable($apiKey) || $member->role === InstitutionRole::SchoolAdmin || $member->role === InstitutionRole::Teacher) {
            throw BusinessRuleException::make('ROLE_MANAGED_BY_PLATFORM', 409);
        }
    }

    /**
     * @param  array{type?: string, targetIds?: list<mixed>}  $scope
     * @return array{0: StaffScopeType, 1: list<int|string>}
     */
    private function scope(Institution $school, string $apiKey, array $scope): array
    {
        $model = RolesCatalog::scopeModel($apiKey);
        $type = (string) ($scope['type'] ?? $model['type']);
        $targets = array_values(array_filter((array) ($scope['targetIds'] ?? []), fn (mixed $id): bool => $id !== null && $id !== ''));

        if ($model['type'] === 'school') {
            if ($type !== 'school' || $targets !== []) {
                throw BusinessRuleException::make('SCOPE_NOT_ALLOWED', 422);
            }

            return [StaffScopeType::WholeSchool, []];
        }

        if ($type !== $model['type']) {
            throw BusinessRuleException::make('SCOPE_NOT_ALLOWED', 422);
        }

        if ($targets === []) {
            throw BusinessRuleException::make('SCOPE_TARGET_REQUIRED', 422);
        }

        if ($model['type'] === 'curriculum') {
            $ids = array_map('intval', $targets);
            $normalised = StaffScope::normalise(['type' => 'courses', 'values' => $ids], $school);
            if (is_string($normalised)) {
                throw BusinessRuleException::make('SCOPE_TARGET_INVALID', 422, ['targetIds' => $targets]);
            }

            return $normalised;
        }

        $stages = array_map('strval', $targets);
        $normalised = StaffScope::normalise(['type' => 'stage', 'values' => $stages], $school);
        if (is_string($normalised)) {
            throw BusinessRuleException::make('SCOPE_TARGET_INVALID', 422, ['targetIds' => $targets]);
        }

        return $normalised;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function permissions(string $apiKey, array $keys): array
    {
        $keys = array_values(array_unique($keys));
        $allowed = RolesCatalog::delegatableKeys($apiKey);
        $rejected = array_values(array_diff($keys, $allowed));
        if ($rejected !== []) {
            throw BusinessRuleException::make('PERMISSION_NOT_DELEGATABLE', 422, ['keys' => $rejected]);
        }

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(InstitutionMember $member, Institution $school): array
    {
        return [
            'role' => RolesCatalog::apiKey($member->role) ?? $member->role->value,
            'scope' => RolesCatalog::presentScope($member, $school),
            'permissions' => array_column(RolesCatalog::presentPermissions($member->delegated_permissions ?? []), 'key'),
        ];
    }
}
