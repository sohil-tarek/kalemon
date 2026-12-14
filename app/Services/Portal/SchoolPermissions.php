<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Models\InstitutionMember;
use App\Services\Portal\Roles\RolesCatalog;

/**
 * The one place that answers "may this school member do X?" in the school portal.
 *
 * - The school admin (principal) and anyone with `has_all_permissions`: everything.
 * - Teachers: nothing here (they have their own dashboard).
 * - Other staff: a read-only baseline, plus what is delegated to them (`delegated_permissions`,
 *   keys of DELEGATIONS). The roles page (/school/roles) will set the delegations; the staff page
 *   only shows them and never grants them.
 * - Exception by design: «معلم مسؤول» is read from the teacher's own `is_supervisor` field
 *   (set on the teachers page), see isSupervisor().
 */
class SchoolPermissions
{
    public const STUDENTS_VIEW = 'students.view';

    public const STUDENTS_CREATE = 'students.create';

    public const STUDENTS_UPDATE = 'students.update';

    public const STUDENTS_DISABLE = 'students.disable';

    public const STUDENTS_DELETE = 'students.delete';

    public const STUDENTS_IMPORT = 'students.import';

    public const STUDENTS_EXPORT = 'students.export';

    public const TEACHERS_VIEW = 'teachers.view';

    public const TEACHERS_CREATE = 'teachers.create';

    public const TEACHERS_UPDATE = 'teachers.update';

    public const TEACHERS_DISABLE = 'teachers.disable';

    public const TEACHERS_DELETE = 'teachers.delete';

    public const TEACHERS_IMPORT = 'teachers.import';

    public const TEACHERS_EXPORT = 'teachers.export';

    public const STAFF_VIEW = 'staff.view';

    public const STAFF_CREATE = 'staff.create';

    public const STAFF_UPDATE = 'staff.update';

    public const STAFF_DISABLE = 'staff.disable';

    public const STAFF_DELETE = 'staff.delete';

    public const STAFF_IMPORT = 'staff.import';

    public const STAFF_EXPORT = 'staff.export';

    public const PARENTS_VIEW = 'parents.view';

    public const PARENTS_CREATE = 'parents.create';

    public const PARENTS_UPDATE = 'parents.update';

    public const PARENTS_DISABLE = 'parents.disable';

    public const PARENTS_DELETE = 'parents.delete';

    public const PARENTS_IMPORT = 'parents.import';

    public const PARENTS_EXPORT = 'parents.export';

    public const GROUPS_VIEW = 'groups.view';

    public const GROUPS_ASSIGN = 'groups.assign';

    public const GROUPS_CREATE = 'groups.create';

    public const GROUPS_UPDATE = 'groups.update';

    public const GROUPS_ARCHIVE = 'groups.archive';

    public const GROUPS_DELETE = 'groups.delete';

    public const GROUPS_EXPORT = 'groups.export';

    public const SCHOOL_VIEW = 'school.view';

    public const REPORTS_VIEW = 'reports.view';

    public const REPORTS_TEACHERS = 'reports.teachers';

    public const REPORTS_AUDIT = 'reports.audit';

    public const REPORTS_SCHEDULE = 'reports.schedule';

    public const BADGES_VIEW = 'badges.view';

    public const BADGES_MANAGE = 'badges.manage';

    public const BADGES_APPROVE = 'badges.approve';

    public const CERTIFICATES_VIEW = 'certificates.view';

    public const CERTIFICATES_ISSUE = 'certificates.issue';

    public const CERTIFICATES_APPROVE = 'certificates.approve';

    public const CERTIFICATES_MANAGE = 'certificates.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const SETTINGS_MANAGE = 'settings.manage';

    /** Never delegatable. Only the school director holds it (the roles screen). */
    public const ROLES_ASSIGN = 'roles.assign';

    /**
     * What every staff member may do without any delegation (read-only).
     */
    public const BASELINE = [self::STUDENTS_VIEW, self::TEACHERS_VIEW, self::STAFF_VIEW, self::PARENTS_VIEW, self::GROUPS_VIEW, self::SCHOOL_VIEW, self::REPORTS_VIEW, self::BADGES_VIEW, self::CERTIFICATES_VIEW];

    /**
     * Delegations the roles page can give (key → the permissions it opens). Keys are what the
     * staff page shows as «الصلاحيات المفوّضة». Some open pages not built yet (empty for now).
     */
    public const DELEGATIONS = [
        'manage_students' => [self::STUDENTS_CREATE, self::STUDENTS_UPDATE, self::STUDENTS_DISABLE, self::STUDENTS_DELETE, self::STUDENTS_EXPORT],
        'manage_teachers' => [self::TEACHERS_CREATE, self::TEACHERS_UPDATE, self::TEACHERS_DISABLE, self::TEACHERS_DELETE, self::TEACHERS_EXPORT],
        'manage_staff' => [self::STAFF_CREATE, self::STAFF_UPDATE, self::STAFF_DISABLE, self::STAFF_DELETE, self::STAFF_EXPORT],
        'manage_parents' => [self::PARENTS_CREATE, self::PARENTS_UPDATE, self::PARENTS_DISABLE, self::PARENTS_DELETE, self::PARENTS_EXPORT],
        'imports' => [self::STUDENTS_IMPORT, self::TEACHERS_IMPORT, self::STAFF_IMPORT, self::PARENTS_IMPORT],
        'groups' => [self::GROUPS_ASSIGN, self::GROUPS_CREATE, self::GROUPS_UPDATE, self::GROUPS_ARCHIVE, self::GROUPS_DELETE, self::GROUPS_EXPORT],
        'reports_sensitive' => [self::REPORTS_TEACHERS, self::REPORTS_AUDIT],
        'report_schedules' => [self::REPORTS_SCHEDULE],
        'badges' => [self::BADGES_MANAGE, self::BADGES_APPROVE],
        'certificates' => [self::CERTIFICATES_ISSUE, self::CERTIFICATES_APPROVE, self::CERTIFICATES_MANAGE],
        'audit_log' => [self::AUDIT_VIEW],
        'school_settings' => [self::SETTINGS_MANAGE],
        'approve_school_library' => [],
        'schedule' => [],
        'warnings' => [],
        'message_parents' => [],
    ];

    public function allows(InstitutionMember $member, string $permission): bool
    {
        return in_array($permission, $this->effective($member), true);
    }

    /**
     * Every permission the member has now.
     *
     * @return list<string>
     */
    public function effective(InstitutionMember $member): array
    {
        if ($member->role === InstitutionRole::Teacher || $member->role === InstitutionRole::None) {
            return [];
        }

        if ($member->role === InstitutionRole::SchoolAdmin || $member->has_all_permissions) {
            return array_values(array_unique([
                ...self::BASELINE,
                ...array_merge(...array_values(self::DELEGATIONS)),
                ...RolesCatalog::allGrants(),
                self::ROLES_ASSIGN,
            ]));
        }

        $granted = self::BASELINE;
        foreach ($member->delegated_permissions ?? [] as $key) {
            array_push($granted, ...(self::DELEGATIONS[$key] ?? []), ...RolesCatalog::grantsFor((string) $key));
        }

        return array_values(array_unique($granted));
    }

    /**
     * The delegations to show for a member: [{key, label}].
     *
     * @return list<array{key: string, label: string}>
     */
    public function delegations(InstitutionMember $member): array
    {
        return array_values(array_map(
            fn (string $key): array => ['key' => $key, 'label' => __('school.delegations.'.$key)],
            array_values(array_intersect(array_keys(self::DELEGATIONS), $member->delegated_permissions ?? [])),
        ));
    }

    /**
     * «معلم مسؤول» (follows self-paced learners). A deliberate exception to the roles model: it is
     * read from the teacher's own `is_supervisor` field, which the teachers page sets — not from
     * the roles page.
     */
    public function isSupervisor(InstitutionMember $member): bool
    {
        return $member->role === InstitutionRole::Teacher && $member->is_supervisor;
    }

    /**
     * @param  list<string>  $permissions
     * @return array<string, bool> e.g. ['students.delete' => true]
     */
    public function map(InstitutionMember $member, array $permissions): array
    {
        return collect($permissions)->mapWithKeys(fn (string $permission): array => [$permission => $this->allows($member, $permission)])->all();
    }
}
