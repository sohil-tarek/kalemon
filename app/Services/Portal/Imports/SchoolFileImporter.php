<?php

namespace App\Services\Portal\Imports;

use App\Enums\AuditCategory;
use App\Enums\StudentImportStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\SchoolImport;
use App\Support\Audit;
use App\Support\Xlsx\XlsxReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The shared upload → validate → commit flow of the school portal's file imports (students,
 * teachers). Row 1 is the header row. A subclass says which fields exist, how a row is checked
 * and how a valid row is created.
 */
abstract class SchoolFileImporter
{
    public const MAX_ROWS = 2000;

    public function __construct(protected XlsxReader $reader) {}

    /** students / teachers */
    abstract public function kind(): string;

    /** @return list<string> */
    abstract public function fields(): array;

    /** @return list<string> */
    abstract public function requiredFields(): array;

    /**
     * Header names (lower case, no spaces / underscores) recognised for each field.
     *
     * @return array<string, list<string>>
     */
    abstract protected function synonyms(): array;

    /**
     * Checks the rows. Each error: {row, field, message}.
     *
     * @param  list<array{row: int, cells: list<string>}>  $rows
     * @param  \Closure(list<string>, string): string  $cell  the trimmed value of a field in a row
     * @return array{0: list<array{row: int, data: array<string, mixed>}>, 1: list<array{row: int|null, field: string|null, message: string}>}
     */
    abstract protected function checkRows(SchoolImport $import, array $rows, \Closure $cell): array;

    /** Throws SEATS_EXCEEDED when the school cannot take this many more. */
    abstract protected function ensureSeats(Institution $school, int $count): void;

    /**
     * Creates one valid row. Returns its id and, when a password was generated, the login to hand over.
     *
     * @param  array<string, mixed>  $data
     * @return array{id: int, credentials: array<string, mixed>|null}
     */
    abstract protected function createRow(Institution $school, array $data): array;

    /** Label of a field for messages. */
    abstract protected function fieldLabel(string $field): string;

    public function upload(Institution $school, UploadedFile $file): SchoolImport
    {
        $extension = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $rows = $this->readFile($file->getRealPath(), $extension);

        if ($rows === []) {
            throw BusinessRuleException::make('IMPORT_FILE_EMPTY', 422);
        }

        $headers = array_map(fn (mixed $cell): string => trim((string) $cell), $rows[0]);
        $path = $file->storeAs('school-imports/'.$school->id, Str::uuid().'.'.$extension, ['disk' => 'local']);

        $import = SchoolImport::query()->create([
            'institution_id' => $school->id,
            'kind' => $this->kind(),
            'uploaded_by' => request()->user()?->getKey(),
            'disk' => 'local',
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 240, ''),
            'status' => StudentImportStatus::Uploaded,
            'headers' => $headers,
            'mapping' => $this->suggestMapping($headers),
        ]);

        Audit::record('school.'.$this->kind().'_import_uploaded', AuditCategory::Institutions, $import, $import->original_name, [
            'rows' => count($rows) - 1,
        ], $school->id);

        return $import;
    }

    /**
     * @param  array<string, int|null>|null  $mapping  field => column index (0-based); null keeps the saved one
     */
    public function validate(SchoolImport $import, ?array $mapping = null): SchoolImport
    {
        $this->ensureNotImported($import);

        if ($mapping !== null) {
            $import->mapping = array_merge(array_fill_keys($this->fields(), null), array_intersect_key($mapping, array_flip($this->fields())));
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
     * @return array{import: SchoolImport, credentials: list<array<string, mixed>>}
     */
    public function commit(SchoolImport $import, Institution $school): array
    {
        $this->ensureNotImported($import);

        if ($import->status === StudentImportStatus::Uploaded) {
            throw BusinessRuleException::make('STUDENT_IMPORT_NOT_VALIDATED', 409);
        }

        [$valid, $errors] = $this->check($import);

        if ($valid === []) {
            throw BusinessRuleException::make('IMPORT_NOTHING_VALID', 422, ['errors' => $errors]);
        }

        $this->ensureSeats($school, count($valid));

        $created = [];
        $credentials = [];

        foreach ($valid as $row) {
            $result = $this->createRow($school, $row['data']);
            $created[] = $result['id'];

            if ($result['credentials'] !== null) {
                $credentials[] = ['row' => $row['row'], ...$result['credentials']];
            }
        }

        $import->forceFill([
            'status' => StudentImportStatus::Imported,
            'result' => [
                'created_count' => count($created),
                'created_ids' => $created,
                'skipped_count' => count(array_unique(array_filter(array_column($errors, 'row')))),
                'skipped' => $errors,
            ],
        ])->save();

        Audit::record('school.'.$this->kind().'_imported', AuditCategory::Institutions, $import, $import->original_name, [
            'created' => count($created),
            'skipped' => $import->result['skipped_count'],
        ], $school->id);

        return ['import' => $import, 'credentials' => $credentials];
    }

    /**
     * Data rows (no header, no blank rows) with their file row numbers.
     *
     * @return list<array{row: int, cells: list<string>}>
     */
    public function dataRows(SchoolImport $import): array
    {
        $rows = $this->readFile(Storage::disk($import->disk)->path($import->path), pathinfo($import->path, PATHINFO_EXTENSION));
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
     * First rows, for the mapping screen.
     *
     * @return list<list<string>>
     */
    public function preview(SchoolImport $import, int $count = 5): array
    {
        return array_map(fn (array $row): array => $row['cells'], array_slice($this->dataRows($import), 0, $count));
    }

    /**
     * @return array<string, string> field => label
     */
    public function fieldLabels(): array
    {
        return collect($this->fields())->mapWithKeys(fn (string $f): array => [$f => $this->fieldLabel($f)])->all();
    }

    /**
     * @return array{0: list<array{row: int, data: array<string, mixed>}>, 1: list<array{row: int|null, field: string|null, message: string}>}
     */
    private function check(SchoolImport $import): array
    {
        $mapping = $import->mapping;
        $errors = [];

        foreach ($this->requiredFields() as $field) {
            if (! isset($mapping[$field]) || ! array_key_exists((int) $mapping[$field], $import->headers)) {
                $errors[] = ['row' => null, 'field' => $field, 'message' => __('school.import.column_missing', ['field' => $this->fieldLabel($field)])];
            }
        }

        if ($errors !== []) {
            return [[], $errors];
        }

        $rows = $this->dataRows($import);

        if (count($rows) > self::MAX_ROWS) {
            return [[], [['row' => null, 'field' => null, 'message' => __('school.import.too_many_rows', ['max' => self::MAX_ROWS])]]];
        }

        $cell = fn (array $cells, string $field): string => isset($mapping[$field]) ? (string) ($cells[(int) $mapping[$field]] ?? '') : '';

        return $this->checkRows($import, $rows, $cell);
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, int|null>
     */
    private function suggestMapping(array $headers): array
    {
        $normalised = array_map(fn (string $h): string => preg_replace('/[\s_\-\.()]+/u', '', mb_strtolower($h)), $headers);
        $mapping = [];

        foreach ($this->fields() as $field) {
            $index = null;
            foreach ($normalised as $i => $header) {
                if (in_array($header, $this->synonyms()[$field] ?? [], true) || $header === str_replace('_', '', $field)) {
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
                while (($line = fgetcsv($handle, escape: '\\')) !== false && count($rows) <= self::MAX_ROWS + 1) {
                    if ($rows === []) {
                        $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($line[0] ?? ''));
                    }
                    $rows[] = $line;
                }
                fclose($handle);

                return $rows;
            }

            return array_values($this->reader->read($path, self::MAX_ROWS + 1))[0] ?? [];
        } catch (Throwable) {
            throw BusinessRuleException::make('IMPORT_FILE_UNREADABLE', 422);
        }
    }

    private function ensureNotImported(SchoolImport $import): void
    {
        if ($import->status === StudentImportStatus::Imported) {
            throw BusinessRuleException::make('IMPORT_ALREADY_APPLIED', 409);
        }
    }
}
