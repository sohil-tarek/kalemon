<?php

namespace App\Services\Portal\Imports;

use App\Actions\School\ManageStaff;
use App\Actions\School\ManageStudents;
use App\Enums\InstitutionRole;
use App\Enums\MemberSource;
use App\Enums\StaffScopeType;
use App\Models\Institution;
use App\Models\SchoolImport;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\StaffScope;
use App\Support\Xlsx\XlsxReader;

/**
 * Staff from a file. Fields: full_name, email, role (required), password, scope (e.g.
 * «الصفوف 4-6», «منهج بارق · نور»; empty = whole school). A `permissions` column may exist only
 * to be refused: a row that tries to grant permissions or the principal role fails.
 */
class StaffImporter extends SchoolFileImporter
{
    public const KIND = 'staff';

    public function __construct(XlsxReader $reader, private ManageStaff $staff)
    {
        parent::__construct($reader);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function fields(): array
    {
        return ['full_name', 'email', 'role', 'password', 'scope', 'permissions'];
    }

    public function requiredFields(): array
    {
        return ['full_name', 'email', 'role'];
    }

    protected function synonyms(): array
    {
        return [
            'full_name' => ['fullname', 'name', 'الاسم', 'اسمالموظف', 'الاسمالكامل', 'اسم'],
            'email' => ['email', 'mail', 'emailaddress', 'البريد', 'البريدالإلكتروني', 'البريدالالكتروني', 'الإيميل', 'الايميل'],
            'role' => ['role', 'الدور', 'الوظيفة'],
            'password' => ['password', 'pass', 'كلمةالمرور', 'كلمةالسر', 'الباسورد'],
            'scope' => ['scope', 'النطاق'],
            'permissions' => ['permissions', 'الصلاحيات', 'الصلاحياتالمفوضة', 'الصلاحياتالمفوّضة', 'كلالصلاحيات'],
        ];
    }

    protected function fieldLabel(string $field): string
    {
        return __('school.staff_attributes.'.$field);
    }

    protected function ensureSeats(Institution $school, int $count): void
    {
        $this->staff->ensureSeats($school, $count);
    }

    protected function createRow(Institution $school, array $data): array
    {
        $generated = $data['password'] === null;
        $data['password'] ??= ManageStudents::generatePassword();
        $member = $this->staff->create($school, $data, app(SchoolContext::class)->member, MemberSource::CsvImport);

        return [
            'id' => $member->id,
            'credentials' => $generated ? ['full_name' => $data['full_name'], 'email' => $data['email'], 'password' => $data['password']] : null,
        ];
    }

    protected function checkRows(SchoolImport $import, array $rows, \Closure $cell): array
    {
        $actor = app(SchoolContext::class)->member;
        $school = $import->institution;
        $taken = ImportChecks::takenEmails(array_map(fn (array $row): string => $cell($row['cells'], 'email'), $rows));
        $seen = [];
        $valid = [];
        $errors = [];

        foreach ($rows as $row) {
            $check = new ImportChecks($row['row']);
            $name = $cell($row['cells'], 'full_name');
            $email = mb_strtolower($cell($row['cells'], 'email'));
            $password = $cell($row['cells'], 'password');

            $check->name($name);
            $check->email($email, $taken, $seen);
            $check->password($password);

            $role = self::role($cell($row['cells'], 'role'));
            if ($role === null) {
                $check->add('role', 'role_unknown');
            } elseif ($role === InstitutionRole::SchoolAdmin) {
                $check->add('role', 'role_principal');
            } elseif ($role->rank() > $actor->role->rank()) {
                $check->add('role', 'role_escalation');
            }

            if ($cell($row['cells'], 'permissions') !== '') {
                $check->add('permissions', 'permissions_not_allowed');
            }

            $parsed = StaffScope::parse($cell($row['cells'], 'scope'), $school);
            $scope = $parsed === null ? 'scope' : StaffScope::normalise($parsed, $school);
            if (is_string($scope)) {
                $check->add('scope', 'scope_invalid');
            }

            if ($check->errors !== []) {
                array_push($errors, ...$check->errors);

                continue;
            }

            $valid[] = ['row' => $row['row'], 'data' => [
                'full_name' => $name,
                'email' => $email,
                'password' => $password === '' ? null : $password,
                'role' => $role,
                'scope_type' => $scope[0] ?? StaffScopeType::WholeSchool,
                'scope_values' => $scope[1] ?? [],
            ]];
        }

        return [$valid, $errors];
    }

    /**
     * A role written as its key (coordinator) or its Arabic / English label (منسق).
     */
    private static function role(string $text): ?InstitutionRole
    {
        $text = mb_strtolower(trim($text));

        foreach (InstitutionRole::staff() as $role) {
            if (in_array($text, [$role->staffValue(), $role->value, mb_strtolower(__('enums.institution_role.'.$role->value, [], 'ar')), mb_strtolower(__('enums.institution_role.'.$role->value, [], 'en'))], true)) {
                return $role;
            }
        }

        return in_array($text, ['مديرة المدرسة', 'مدير', 'مديرة', 'المدير'], true) ? InstitutionRole::SchoolAdmin : null;
    }
}
