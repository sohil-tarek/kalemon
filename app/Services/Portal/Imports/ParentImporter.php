<?php

namespace App\Services\Portal\Imports;

use App\Actions\School\ManageParents;
use App\Actions\School\ManageStudents;
use App\Enums\GuardianSource;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\SchoolImport;
use App\Support\Xlsx\XlsxReader;

/**
 * Guardians from a file. Fields: full_name, email, student (the student's email or id in this
 * school) — required — and password. Each row links the guardian to that student; the guardian
 * confirms their email like one added by hand. Source "import".
 */
class ParentImporter extends SchoolFileImporter
{
    public const KIND = 'parents';

    public function __construct(XlsxReader $reader, private ManageParents $parents)
    {
        parent::__construct($reader);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function fields(): array
    {
        return ['full_name', 'email', 'student', 'password'];
    }

    public function requiredFields(): array
    {
        return ['full_name', 'email', 'student'];
    }

    protected function synonyms(): array
    {
        return [
            'full_name' => ['fullname', 'name', 'parentname', 'الاسم', 'اسموليالأمر', 'اسموليالامر', 'اسم'],
            'email' => ['email', 'mail', 'parentemail', 'البريد', 'البريدالإلكتروني', 'البريدالالكتروني', 'الإيميل', 'الايميل', 'بريدوليالأمر'],
            'student' => ['student', 'studentemail', 'studentid', 'الطالب', 'الابن', 'بريدالطالب', 'معرفالطالب', 'رقمالطالب'],
            'password' => ['password', 'pass', 'كلمةالمرور', 'كلمةالسر', 'الباسورد'],
        ];
    }

    protected function fieldLabel(string $field): string
    {
        return __('school.parent_attributes.'.$field);
    }

    protected function ensureSeats(Institution $school, int $count): void
    {
        // Guardians do not use seats.
    }

    protected function createRow(Institution $school, array $data): array
    {
        $generated = $data['password'] === null;
        $data['password'] ??= ManageStudents::generatePassword();
        $row = $this->parents->create($school, $data, GuardianSource::Import);

        return [
            'id' => $row->id,
            'credentials' => $generated ? ['full_name' => $data['full_name'], 'email' => $data['email'], 'password' => $data['password']] : null,
        ];
    }

    protected function checkRows(SchoolImport $import, array $rows, \Closure $cell): array
    {
        $students = Learner::query()->where('institution_id', $import->institution_id)->with('user:id,email')->get(['id', 'user_id']);
        $byEmail = $students->filter(fn (Learner $l) => $l->user !== null)->keyBy(fn (Learner $l): string => mb_strtolower($l->user->email));
        $byId = $students->keyBy('id');
        $taken = ImportChecks::takenEmails(array_map(fn (array $row): string => $cell($row['cells'], 'email'), $rows));
        $seen = [];
        $valid = [];
        $errors = [];

        foreach ($rows as $row) {
            $check = new ImportChecks($row['row']);
            $name = $cell($row['cells'], 'full_name');
            $email = mb_strtolower($cell($row['cells'], 'email'));
            $password = $cell($row['cells'], 'password');
            $studentKey = mb_strtolower($cell($row['cells'], 'student'));

            $check->name($name);
            $check->email($email, $taken, $seen);
            $check->password($password);

            $student = ctype_digit($studentKey) ? $byId->get((int) $studentKey) : $byEmail->get($studentKey);
            if ($student === null) {
                $check->add('student', 'student_missing');
            }

            if ($check->errors !== []) {
                array_push($errors, ...$check->errors);

                continue;
            }

            $valid[] = ['row' => $row['row'], 'data' => [
                'full_name' => $name,
                'email' => $email,
                'password' => $password === '' ? null : $password,
                'student_id' => $student->id,
            ]];
        }

        return [$valid, $errors];
    }
}
