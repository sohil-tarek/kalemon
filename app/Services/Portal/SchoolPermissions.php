<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Models\InstitutionMember;

/**
 * The one place that answers "may this school member do X?" in the school portal.
 *
 * Hook for the roles page (/school/roles): for now a school admin may do everything and a
 * teacher nothing here. When school roles are stored, only this class changes.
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

    public const GROUPS_VIEW = 'groups.view';

    public const GROUPS_ASSIGN = 'groups.assign';

    public const SCHOOL_VIEW = 'school.view';

    public function allows(InstitutionMember $member, string $permission): bool
    {
        return $member->role === InstitutionRole::SchoolAdmin;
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
