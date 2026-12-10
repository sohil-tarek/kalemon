<?php

namespace App\Services\Portal\Imports;

use App\Actions\School\ManageStudents;
use App\Enums\StudentSource;
use App\Http\Requests\Portal\School\StudentRequest;
use App\Models\Institution;
use App\Models\LearnerGroup;
use App\Models\SchoolImport;
use App\Services\Portal\GuardianLinker;
use App\Support\Xlsx\XlsxReader;

/**
 * Students from a file. Fields: full_name, email, age (required), password, group (group names,
 * several separated by | or ،), parent_contact. Source "import".
 */
class StudentImporter extends SchoolFileImporter
{
    public function __construct(XlsxReader $reader, private ManageStudents $students)
    {
        parent::__construct($reader);
    }

    public function kind(): string
    {
        return SchoolImport::STUDENTS;
    }

    public function fields(): array
    {
        return ['full_name', 'email', 'age', 'password', 'group', 'parent_contact'];
    }

    public function requiredFields(): array
    {
        return ['full_name', 'email', 'age'];
    }

    protected function synonyms(): array
    {
        return [
            'full_name' => ['fullname', 'name', 'studentname', 'الاسم', 'اسمالطالب', 'الاسمالكامل', 'اسم'],
            'email' => ['email', 'mail', 'emailaddress', 'البريد', 'البريدالإلكتروني', 'البريدالالكتروني', 'الإيميل', 'الايميل', 'بريدالطالب'],
            'age' => ['age', 'العمر', 'السن'],
            'password' => ['password', 'pass', 'كلمةالمرور', 'كلمةالسر', 'الباسورد'],
            'group' => ['group', 'groups', 'groupname', 'class', 'المجموعة', 'المجموعات', 'الفصل'],
            'parent_contact' => ['parent', 'parentcontact', 'parentemail', 'parentphone', 'guardian', 'وليالأمر', 'وليالامر', 'بريدوليالأمر', 'رقموليالأمر', 'تواصلوليالأمر'],
        ];
    }

    protected function fieldLabel(string $field): string
    {
        return __('school.attributes.'.$field);
    }

    protected function ensureSeats(Institution $school, int $count): void
    {
        $this->students->ensureSeats($school, $count);
    }

    protected function createRow(Institution $school, array $data): array
    {
        $generated = $data['password'] === null;
        $data['password'] ??= ManageStudents::generatePassword();
        $learner = $this->students->create($school, $data, StudentSource::Import);

        return [
            'id' => $learner->id,
            'credentials' => $generated ? ['full_name' => $learner->name, 'email' => $data['email'], 'password' => $data['password']] : null,
        ];
    }

    protected function checkRows(SchoolImport $import, array $rows, \Closure $cell): array
    {
        $groups = LearnerGroup::query()->open()->where('institution_id', $import->institution_id)->get(['id', 'name', 'course_id'])
            ->keyBy(fn (LearnerGroup $group): string => mb_strtolower(trim($group->name)));
        $taken = ImportChecks::takenEmails(array_map(fn (array $row): string => $cell($row['cells'], 'email'), $rows));
        $seen = [];
        $valid = [];
        $errors = [];

        foreach ($rows as $row) {
            $check = new ImportChecks($row['row']);
            $name = $cell($row['cells'], 'full_name');
            $email = mb_strtolower($cell($row['cells'], 'email'));
            $age = $cell($row['cells'], 'age');
            $password = $cell($row['cells'], 'password');
            $groupCell = $cell($row['cells'], 'group');
            $contact = $cell($row['cells'], 'parent_contact');

            $check->name($name);
            $check->email($email, $taken, $seen);
            $check->password($password);

            if (! preg_match('/^\d{1,2}$/', $age) || (int) $age < 6 || (int) $age > 20) {
                $check->add('age', 'age_range');
            }

            $groupIds = [];
            if ($groupCell !== '') {
                $courses = [];
                foreach (ImportChecks::split($groupCell) as $groupName) {
                    $group = $groups->get(mb_strtolower($groupName));
                    if ($group === null) {
                        $check->add('group', 'group_missing', ['group' => $groupName]);

                        continue;
                    }
                    if (isset($courses[$group->course_id])) {
                        $check->add('group', 'course_repeated');
                    }
                    $courses[$group->course_id] = true;
                    $groupIds[] = $group->id;
                }
            }

            if ($contact !== '' && ! GuardianLinker::isEmail($contact) && preg_match(StudentRequest::PHONE, $contact) !== 1) {
                $check->add('parent_contact', 'parent_contact_format');
            }

            if ($check->errors !== []) {
                array_push($errors, ...$check->errors);

                continue;
            }

            $valid[] = ['row' => $row['row'], 'data' => [
                'full_name' => $name,
                'email' => $email,
                'age' => (int) $age,
                'password' => $password === '' ? null : $password,
                'group_ids' => array_values(array_unique($groupIds)),
                'parent_contact' => $contact === '' ? null : $contact,
            ]];
        }

        return [$valid, $errors];
    }
}
