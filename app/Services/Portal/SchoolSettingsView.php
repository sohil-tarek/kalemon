<?php

namespace App\Services\Portal;

use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Support\SchoolLogo;

/**
 * The school settings page: identity, seat usage, and whether the caller may edit.
 * The school always comes from the authenticated session.
 */
class SchoolSettingsView
{
    public function __construct(private SchoolPermissions $permissions) {}

    /**
     * @return array{identity: array<string, mixed>, seats: array<string, mixed>, permissions: array{canEdit: bool}, settingsVersion: int}
     */
    public function page(Institution $school, InstitutionMember $member): array
    {
        return [
            'identity' => $this->identity($school),
            'seats' => $this->seats($school),
            'permissions' => ['canEdit' => $this->permissions->allows($member, SchoolPermissions::SETTINGS_MANAGE)],
            'settingsVersion' => (int) $school->settings_version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function identity(Institution $school): array
    {
        return [
            'nameAr' => $school->name,
            'nameEn' => $school->name_en,
            'email' => $this->email($school),
            'emailEditable' => false,
            'emailLockedReason' => __('school_settings.email_locked'),
            'timezone' => SchoolSettingsCatalog::timezoneFor($school->timezone),
            'logo' => SchoolLogo::present($school),
            'settingsVersion' => (int) $school->settings_version,
        ];
    }

    /**
     * @return array{students: array{used: int, limit: int, atLimit: bool}, teachers: array{used: int, limit: int, atLimit: bool}}
     */
    public function seats(Institution $school): array
    {
        $students = $school->usedStudentSeats();
        $teachers = $school->usedTeacherSeats();

        return [
            'students' => $this->seat($students, (int) $school->student_seats),
            'teachers' => $this->seat($teachers, (int) $school->teacher_seats),
        ];
    }

    public function email(Institution $school): ?string
    {
        return $school->admins()->with('user')->orderBy('id')->first()?->user?->email;
    }

    /**
     * @return array{used: int, limit: int, atLimit: bool}
     */
    private function seat(int $used, int $limit): array
    {
        return ['used' => $used, 'limit' => $limit, 'atLimit' => $used >= $limit];
    }
}
