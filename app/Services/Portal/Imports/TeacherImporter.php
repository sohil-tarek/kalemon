<?php

namespace App\Services\Portal\Imports;

use App\Actions\School\ManageTeachers;
use App\Enums\MemberSource;
use App\Models\Institution;
use App\Models\SchoolImport;
use App\Support\Xlsx\XlsxReader;

/**
 * Teachers from a file. Fields: full_name, email (required), password, courses (course names,
 * several separated by | or ،), is_supervisor (نعم / yes / 1). Source csv_import.
 */
class TeacherImporter extends SchoolFileImporter
{
    private const YES = ['نعم', 'اه', 'أيوه', 'ايوه', 'yes', 'y', 'true', '1', '✓'];

    private const NO = ['لا', 'no', 'n', 'false', '0', ''];

    public function __construct(XlsxReader $reader, private ManageTeachers $teachers)
    {
        parent::__construct($reader);
    }

    public function kind(): string
    {
        return SchoolImport::TEACHERS;
    }

    public function fields(): array
    {
        return ['full_name', 'email', 'password', 'courses', 'is_supervisor'];
    }

    public function requiredFields(): array
    {
        return ['full_name', 'email'];
    }

    protected function synonyms(): array
    {
        return [
            'full_name' => ['fullname', 'name', 'teachername', 'الاسم', 'اسمالمعلم', 'الاسمالكامل', 'اسم'],
            'email' => ['email', 'mail', 'emailaddress', 'البريد', 'البريدالإلكتروني', 'البريدالالكتروني', 'الإيميل', 'الايميل'],
            'password' => ['password', 'pass', 'كلمةالمرور', 'كلمةالسر', 'الباسورد'],
            'courses' => ['courses', 'course', 'الكورسات', 'الكورس', 'المقررات', 'المنهج', 'المناهج'],
            'is_supervisor' => ['issupervisor', 'supervisor', 'معلممسؤول', 'مسؤول', 'مشرف'],
        ];
    }

    protected function fieldLabel(string $field): string
    {
        return __('school.teacher_attributes.'.$field);
    }

    protected function ensureSeats(Institution $school, int $count): void
    {
        $this->teachers->ensureSeats($school, $count);
    }

    protected function createRow(Institution $school, array $data): array
    {
        $generated = $data['password'] === null;
        $data['password'] ??= ManageTeachers::generatePassword();
        $teacher = $this->teachers->create($school, $data, MemberSource::CsvImport);

        return [
            'id' => $teacher->id,
            'credentials' => $generated ? ['full_name' => $data['full_name'], 'email' => $data['email'], 'password' => $data['password']] : null,
        ];
    }

    protected function checkRows(SchoolImport $import, array $rows, \Closure $cell): array
    {
        $courses = $import->institution->courses()->wherePivot('is_enabled', true)->get(['courses.id', 'courses.name'])
            ->keyBy(fn ($course): string => mb_strtolower(trim($course->name)));
        $taken = ImportChecks::takenEmails(array_map(fn (array $row): string => $cell($row['cells'], 'email'), $rows));
        $seen = [];
        $valid = [];
        $errors = [];

        foreach ($rows as $row) {
            $check = new ImportChecks($row['row']);
            $name = $cell($row['cells'], 'full_name');
            $email = mb_strtolower($cell($row['cells'], 'email'));
            $password = $cell($row['cells'], 'password');
            $supervisor = mb_strtolower($cell($row['cells'], 'is_supervisor'));

            $check->name($name);
            $check->email($email, $taken, $seen);
            $check->password($password);

            $courseIds = [];
            foreach (ImportChecks::split($cell($row['cells'], 'courses')) as $courseName) {
                $course = $courses->get(mb_strtolower($courseName));
                $course === null ? $check->add('courses', 'course_missing', ['course' => $courseName]) : $courseIds[] = $course->id;
            }

            if (! in_array($supervisor, [...self::YES, ...self::NO], true)) {
                $check->add('is_supervisor', 'yes_no');
            }

            if ($check->errors !== []) {
                array_push($errors, ...$check->errors);

                continue;
            }

            $valid[] = ['row' => $row['row'], 'data' => [
                'full_name' => $name,
                'email' => $email,
                'password' => $password === '' ? null : $password,
                'course_ids' => array_values(array_unique($courseIds)),
                'is_supervisor' => in_array($supervisor, self::YES, true),
            ]];
        }

        return [$valid, $errors];
    }
}
