<?php

namespace App\Services\Portal;

use App\Actions\School\ManageStudents;
use App\Enums\AuditCategory;
use App\Enums\StudentImportStatus;
use App\Enums\StudentSource;
use App\Exceptions\BusinessRuleException;
use App\Http\Requests\Portal\School\StudentRequest;
use App\Models\Institution;
use App\Models\LearnerGroup;
use App\Models\StudentImport;
use App\Models\User;
use App\Support\Audit;
use App\Support\Xlsx\XlsxReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Students from a CSV / XLSX file: upload (columns + suggested mapping) → validate (errors row by
 * row) → commit (creates the valid rows, source "import"). Row 1 is the header row.
 */
class StudentImporter
{
    public const FIELDS = ['full_name', 'email', 'age', 'password', 'group', 'parent_contact'];

    public const REQUIRED = ['full_name', 'email', 'age'];

    public const MAX_ROWS = 2000;

    private const SYNONYMS = [
        'full_name' => ['fullname', 'name', 'studentname', 'الاسم', 'اسمالطالب', 'الاسمالكامل', 'اسم'],
        'email' => ['email', 'mail', 'emailaddress', 'البريد', 'البريدالإلكتروني', 'البريدالالكتروني', 'الإيميل', 'الايميل', 'بريدالطالب'],
        'age' => ['age', 'العمر', 'السن'],
        'password' => ['password', 'pass', 'كلمةالمرور', 'كلمةالسر', 'الباسورد'],
        'group' => ['group', 'groups', 'groupname', 'class', 'المجموعة', 'المجموعات', 'الفصل'],
        'parent_contact' => ['parent', 'parentcontact', 'parentemail', 'parentphone', 'guardian', 'وليالأمر', 'وليالامر', 'بريدوليالأمر', 'رقموليالأمر', 'تواصلوليالأمر'],
    ];

    public function __construct(private ManageStudents $students, private XlsxReader $reader) {}

    public function upload(Institution $school, UploadedFile $file): StudentImport
    {
        $extension = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $rows = $this->readFile($file->getRealPath(), $extension);

        if ($rows === []) {
            throw BusinessRuleException::make('IMPORT_FILE_EMPTY', 422);
        }

        $headers = array_map(fn (mixed $cell): string => trim((string) $cell), $rows[0]);
        $path = $file->storeAs('student-imports/'.$school->id, Str::uuid().'.'.$extension, ['disk' => 'local']);

        $import = StudentImport::query()->create([
            'institution_id' => $school->id,
            'uploaded_by' => request()->user()?->getKey(),
            'disk' => 'local',
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 240, ''),
            'status' => StudentImportStatus::Uploaded,
            'headers' => $headers,
            'mapping' => $this->suggestMapping($headers),
        ]);

        Audit::record('school.students_import_uploaded', AuditCategory::Institutions, $import, $import->original_name, [
            'rows' => count($rows) - 1,
        ], $school->id);

        return $import;
    }

    /**
     * Data rows (no header, no blank rows) with their file row numbers.
     *
     * @return list<array{row: int, cells: list<string>}>
     */
    public function dataRows(StudentImport $import): array
    {
        $disk = Storage::disk($import->disk);
        $rows = $this->readFile($disk->path($import->path), pathinfo($import->path, PATHINFO_EXTENSION));
        $data = [];

        foreach (array_slice($rows, 1) as $i => $cells) {
            $cells = array_map(fn (mixed $cell): string => trim((string) $cell), $cells);
            if (implode('', $cells) !== '') {
                $data[] = ['row' => $i + 2, 'cells' => $cells];
            }
        }

        return $data;
    }

    /**
     * @param  array<string, int|null>|null  $mapping  field => column index (0-based); null keeps the saved one
     */
    public function validate(StudentImport $import, ?array $mapping = null): StudentImport
    {
        $this->ensureNotImported($import);

        if ($mapping !== null) {
            $import->mapping = array_merge(array_fill_keys(self::FIELDS, null), array_intersect_key($mapping, array_flip(self::FIELDS)));
        }

        [$valid, $errors] = $this->check($import);

        $import->forceFill([
            'report' => [
                'rows_count' => count($this->dataRows($import)),
                'valid_count' => count($valid),
                'error_count' => count($errors),
                'errors' => $errors,
            ],
            'status' => $errors === [] ? StudentImportStatus::Validated : StudentImportStatus::FailedValidation,
        ])->save();

        return $import;
    }

    /**
     * Creates the valid rows; rows with errors are skipped and reported.
     *
     * @return array{import: StudentImport, credentials: list<array<string, mixed>>}
     */
    public function commit(StudentImport $import, Institution $school): array
    {
        $this->ensureNotImported($import);

        if ($import->status === StudentImportStatus::Uploaded) {
            throw BusinessRuleException::make('STUDENT_IMPORT_NOT_VALIDATED', 409);
        }

        [$valid, $errors] = $this->check($import);

        if ($valid === []) {
            throw BusinessRuleException::make('IMPORT_NOTHING_VALID', 422, ['errors' => $errors]);
        }

        $this->students->ensureSeats($school, count($valid));

        $created = [];
        $credentials = [];

        foreach ($valid as $row) {
            $generated = $row['data']['password'] === null;
            $row['data']['password'] ??= ManageStudents::generatePassword();
            $learner = $this->students->create($school, $row['data'], StudentSource::Import);
            $created[] = $learner->id;

            if ($generated) {
                $credentials[] = ['row' => $row['row'], 'full_name' => $learner->name, 'email' => $row['data']['email'], 'password' => $row['data']['password']];
            }
        }

        $import->forceFill([
            'status' => StudentImportStatus::Imported,
            'result' => [
                'created_count' => count($created),
                'student_ids' => $created,
                'skipped_count' => count(array_unique(array_column($errors, 'row'))),
                'skipped' => $errors,
            ],
        ])->save();

        Audit::record('school.students_imported', AuditCategory::Institutions, $import, $import->original_name, [
            'created' => count($created),
            'skipped' => $import->result['skipped_count'],
        ], $school->id);

        return ['import' => $import, 'credentials' => $credentials];
    }

    /**
     * @return array{0: list<array{row: int, data: array<string, mixed>}>, 1: list<array{row: int|null, field: string|null, message: string}>}
     */
    private function check(StudentImport $import): array
    {
        $mapping = $import->mapping;
        $errors = [];

        foreach (self::REQUIRED as $field) {
            if (! isset($mapping[$field]) || $mapping[$field] === null || ! array_key_exists((int) $mapping[$field], $import->headers)) {
                $errors[] = ['row' => null, 'field' => $field, 'message' => __('school.import.column_missing', ['field' => __('school.attributes.'.$field)])];
            }
        }

        if ($errors !== []) {
            return [[], $errors];
        }

        $rows = $this->dataRows($import);

        if (count($rows) > self::MAX_ROWS) {
            return [[], [['row' => null, 'field' => null, 'message' => __('school.import.too_many_rows', ['max' => self::MAX_ROWS])]]];
        }

        $groups = LearnerGroup::query()->where('institution_id', $import->institution_id)->get(['id', 'name', 'course_id'])
            ->keyBy(fn (LearnerGroup $group): string => mb_strtolower(trim($group->name)));
        $cell = fn (array $cells, string $field): string => isset($mapping[$field]) && $mapping[$field] !== null ? (string) ($cells[(int) $mapping[$field]] ?? '') : '';
        $emails = array_map(fn (array $row): string => mb_strtolower($cell($row['cells'], 'email')), $rows);
        $taken = User::query()->whereIn('email', array_filter($emails))->pluck('email')->map(fn (string $e): string => mb_strtolower($e))->flip();
        $seen = [];
        $valid = [];

        foreach ($rows as $row) {
            $rowErrors = [];
            $add = function (string $field, string $key, array $replace = []) use (&$rowErrors, $row): void {
                $rowErrors[] = ['row' => $row['row'], 'field' => $field, 'message' => __('school.import.'.$key, $replace)];
            };

            $name = $cell($row['cells'], 'full_name');
            $email = mb_strtolower($cell($row['cells'], 'email'));
            $age = $cell($row['cells'], 'age');
            $password = $cell($row['cells'], 'password');
            $groupCell = $cell($row['cells'], 'group');
            $contact = $cell($row['cells'], 'parent_contact');

            if ($name === '' || mb_strlen($name) > 150) {
                $add('full_name', 'name_required');
            }

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $add('email', 'email_invalid');
            } elseif (isset($taken[$email])) {
                $add('email', 'email_taken');
            } elseif (isset($seen[$email])) {
                $add('email', 'email_repeated', ['row' => $seen[$email]]);
            }

            if (! preg_match('/^\d{1,2}$/', $age) || (int) $age < 6 || (int) $age > 20) {
                $add('age', 'age_range');
            }

            if ($password !== '' && mb_strlen($password) < 8) {
                $add('password', 'password_short');
            }

            $groupIds = [];
            if ($groupCell !== '') {
                $courses = [];
                foreach (preg_split('/\s*[|،,;]\s*/u', $groupCell, -1, PREG_SPLIT_NO_EMPTY) as $groupName) {
                    $group = $groups->get(mb_strtolower($groupName));
                    if ($group === null) {
                        $add('group', 'group_missing', ['group' => $groupName]);

                        continue;
                    }
                    if (isset($courses[$group->course_id])) {
                        $add('group', 'course_repeated');
                    }
                    $courses[$group->course_id] = true;
                    $groupIds[] = $group->id;
                }
            }

            if ($contact !== '' && ! GuardianLinker::isEmail($contact) && preg_match(StudentRequest::PHONE, $contact) !== 1) {
                $add('parent_contact', 'parent_contact_format');
            }

            if ($email !== '') {
                $seen[$email] ??= $row['row'];
            }

            if ($rowErrors !== []) {
                array_push($errors, ...$rowErrors);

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

    /**
     * @param  list<string>  $headers
     * @return array<string, int|null>
     */
    private function suggestMapping(array $headers): array
    {
        $normalised = array_map(fn (string $h): string => preg_replace('/[\s_\-\.()]+/u', '', mb_strtolower($h)), $headers);
        $mapping = [];

        foreach (self::FIELDS as $field) {
            $index = null;
            foreach ($normalised as $i => $header) {
                if (in_array($header, self::SYNONYMS[$field], true) || $header === str_replace('_', '', $field)) {
                    $index = $i;
                    break;
                }
            }
            $mapping[$field] = $index;
        }

        return $mapping;
    }

    /**
     * @return list<list<string|null>>
     */
    private function readFile(string $path, string $extension): array
    {
        try {
            if ($extension === 'csv') {
                $rows = [];
                $handle = fopen($path, 'r');
                $first = true;
                while (($line = fgetcsv($handle, escape: '\\')) !== false && count($rows) <= self::MAX_ROWS + 1) {
                    if ($first) {
                        $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($line[0] ?? ''));
                        $first = false;
                    }
                    $rows[] = $line;
                }
                fclose($handle);

                return $rows;
            }

            $sheets = $this->reader->read($path, self::MAX_ROWS + 1);

            return array_values($sheets)[0] ?? [];
        } catch (RuntimeException|Throwable) {
            throw BusinessRuleException::make('IMPORT_FILE_UNREADABLE', 422);
        }
    }

    private function ensureNotImported(StudentImport $import): void
    {
        if ($import->status === StudentImportStatus::Imported) {
            throw BusinessRuleException::make('IMPORT_ALREADY_APPLIED', 409);
        }
    }

    /**
     * Preview for the mapping screen: first rows as read.
     *
     * @return list<list<string>>
     */
    public function preview(StudentImport $import, int $count = 5): array
    {
        return array_map(fn (array $row): array => $row['cells'], array_slice($this->dataRows($import), 0, $count));
    }

    /**
     * @return Collection<int, string>
     */
    public static function fields(): Collection
    {
        return collect(self::FIELDS)->mapWithKeys(fn (string $f): array => [$f => __('school.attributes.'.$f)]);
    }
}
