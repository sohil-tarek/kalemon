<?php

namespace App\Services\Portal\Roles;

use App\Enums\InstitutionRole;
use App\Enums\StaffScopeType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Services\Portal\StaffScope;

/**
 * Reads config/school_roles.php — the only source for the roles screen.
 */
class RolesCatalog
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function roles(): array
    {
        return config('school_roles.roles');
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function role(string $key): ?array
    {
        $role = self::roles()[$key] ?? null;

        return is_array($role) ? $role : null;
    }

    public static function apiKey(InstitutionRole $role): ?string
    {
        foreach (self::roles() as $key => $definition) {
            if ($definition['stored'] === $role->value) {
                return $key;
            }
        }

        return null;
    }

    public static function institutionRole(string $apiKey): ?InstitutionRole
    {
        $stored = self::role($apiKey)['stored'] ?? null;

        return is_string($stored) ? InstitutionRole::tryFrom($stored) : null;
    }

    public static function assignable(string $apiKey): bool
    {
        return (bool) (self::role($apiKey)['assignable'] ?? false);
    }

    /**
     * @return array{type: string, multiple: bool, editable: bool}
     */
    public static function scopeModel(string $apiKey): array
    {
        $scope = self::role($apiKey)['scope'] ?? ['type' => 'school', 'multiple' => false, 'editable' => false];

        return [
            'type' => (string) $scope['type'],
            'multiple' => (bool) $scope['multiple'],
            'editable' => (bool) $scope['editable'],
        ];
    }

    /**
     * Permissions a director may grant to this role (matrix cell = delegated).
     *
     * @return list<array{key: string, label: string}>
     */
    public static function delegatable(string $apiKey): array
    {
        $items = [];
        foreach (self::permissions() as $permission) {
            if (($permission['levels'][$apiKey] ?? 'none') === 'delegated') {
                $items[] = ['key' => $permission['key'], 'label' => $permission['label']];
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    public static function delegatableKeys(string $apiKey): array
    {
        return array_column(self::delegatable($apiKey), 'key');
    }

    /**
     * Portal permissions opened by one stored key (catalog key or a legacy staff-page key).
     * `roles.assign` never expands.
     *
     * @return list<string>
     */
    public static function grantsFor(string $key): array
    {
        $catalogKey = self::permissionsByKey()[$key]['key'] ?? (config('school_roles.legacy')[$key] ?? null);
        if (! is_string($catalogKey) || $catalogKey === 'roles.assign') {
            return [];
        }

        return array_values(self::permissionsByKey()[$catalogKey]['grants'] ?? []);
    }

    /**
     * Every portal permission the catalog can open (the director holds these).
     *
     * @return list<string>
     */
    public static function allGrants(): array
    {
        $grants = [];
        foreach (self::permissions() as $permission) {
            if ($permission['key'] === 'roles.assign') {
                continue;
            }
            array_push($grants, ...$permission['grants']);
        }

        return array_values(array_unique($grants));
    }

    /**
     * @param  list<string>  $stored
     * @return list<array{key: string, label: string}>
     */
    public static function presentPermissions(array $stored): array
    {
        $seen = [];
        $items = [];
        foreach ($stored as $key) {
            $catalogKey = isset(self::permissionsByKey()[$key]) ? $key : (config('school_roles.legacy')[$key] ?? null);
            if (! is_string($catalogKey) || isset($seen[$catalogKey]) || $catalogKey === 'roles.assign') {
                continue;
            }
            $permission = self::permissionsByKey()[$catalogKey] ?? null;
            if ($permission === null) {
                continue;
            }
            $seen[$catalogKey] = true;
            $items[] = ['key' => $catalogKey, 'label' => $permission['label']];
        }

        return $items;
    }

    /**
     * @return list<array{key: string, label: string, permissions: list<array<string, mixed>>}>
     */
    public static function matrixGroups(): array
    {
        return array_map(function (array $group): array {
            return [
                'key' => $group['key'],
                'label' => $group['label'],
                'permissions' => array_map(fn (array $permission): array => [
                    'key' => $permission['key'],
                    'label' => $permission['label'],
                    'levels' => $permission['levels'],
                ], $group['permissions']),
            ];
        }, config('school_roles.groups'));
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    public static function roleColumns(): array
    {
        $columns = [];
        foreach (self::roles() as $key => $role) {
            $columns[] = ['key' => $key, 'label' => $role['label']];
        }

        return $columns;
    }

    /**
     * @return array{type: string|null, label: string, targets: list<array{id: string, name: string}>}
     */
    public static function presentScope(InstitutionMember $member, Institution $school): array
    {
        if ($member->role === InstitutionRole::None || self::apiKey($member->role) === null) {
            return ['type' => null, 'label' => '—', 'targets' => []];
        }

        $model = self::scopeModel((string) self::apiKey($member->role));
        $stored = $member->scope_type ?? StaffScopeType::WholeSchool;
        $values = $member->scope_values ?? [];

        if ($model['type'] === 'school') {
            return ['type' => 'school', 'label' => 'المدرسة كاملة', 'targets' => []];
        }

        $type = match ($stored) {
            StaffScopeType::Courses => 'curriculum',
            StaffScopeType::Stage, StaffScopeType::Grades => 'stage',
            default => 'school',
        };

        return [
            'type' => $type,
            'label' => StaffScope::present($member)['label'],
            'targets' => self::targets($school, $stored, $values),
        ];
    }

    /**
     * @param  list<int|string>  $values
     * @return list<array{id: string, name: string}>
     */
    private static function targets(Institution $school, StaffScopeType $type, array $values): array
    {
        if ($type === StaffScopeType::Courses && $school !== null) {
            $courses = $school->courses()->whereIn('courses.id', $values)->get(['courses.id', 'courses.name']);

            return $courses->map(fn (Course $course): array => ['id' => (string) $course->id, 'name' => $course->name])->all();
        }

        if ($type === StaffScopeType::Stage) {
            return array_map(fn (string $stage): array => ['id' => $stage, 'name' => __('school.stages.'.$stage)], array_map('strval', $values));
        }

        if ($type === StaffScopeType::Grades) {
            return array_map(fn (int|string $grade): array => ['id' => (string) $grade, 'name' => 'الصف '.$grade], $values);
        }

        return [];
    }

    /**
     * @return list<array{key: string, label: string, grants: list<string>, levels: array<string, string>}>
     */
    private static function permissions(): array
    {
        $permissions = [];
        foreach (config('school_roles.groups') as $group) {
            array_push($permissions, ...$group['permissions']);
        }

        return $permissions;
    }

    /**
     * @return array<string, array{key: string, label: string, grants: list<string>, levels: array<string, string>}>
     */
    private static function permissionsByKey(): array
    {
        $indexed = [];
        foreach (self::permissions() as $permission) {
            $indexed[$permission['key']] = $permission;
        }

        return $indexed;
    }
}
