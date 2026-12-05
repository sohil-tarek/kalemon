<?php

namespace App\Actions\Imports;

use App\Actions\Media\ManageMedia;
use App\Enums\AuditCategory;
use App\Enums\ImportGoal;
use App\Enums\ImportStatus;
use App\Enums\MediaKind;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\ExcelImport;
use App\Services\Import\ImportApplier;
use App\Services\Import\ImportValidator;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * "رفع كورس من إكسل" (4-step wizard): upload → check → review the report → import.
 * The check runs right after upload and again just before importing, against the course as it is then.
 */
class ManageImports
{
    public function __construct(
        private ManageMedia $media,
        private ImportValidator $validator,
        private ImportApplier $applier,
    ) {}

    public function upload(UploadedFile $file, ImportGoal $goal, ?Course $course): ExcelImport
    {
        $import = DB::transaction(function () use ($file, $goal, $course): ExcelImport {
            $media = $this->media->upload($file, MediaKind::Xlsx);

            $import = ExcelImport::query()->create([
                'goal' => $goal,
                'course_id' => $course?->id,
                'file_media_id' => $media->id,
                'status' => ImportStatus::Uploaded,
                'uploaded_by' => request()->user()?->getKey(),
            ]);

            Audit::record('import.uploaded', AuditCategory::Content, $import, $this->label($import), ['goal' => $goal->value]);

            return $import;
        });

        return $this->check($import);
    }

    /**
     * Checks (or re-checks) the file and stores the report.
     */
    public function check(ExcelImport $import): ExcelImport
    {
        $this->ensureNotImported($import);
        $result = $this->run($import);

        $import->update([
            'status' => $result['report']['ok'] ? ImportStatus::Validated : ImportStatus::FailedValidation,
            'validation_report' => [...$result['report'], 'plan' => $result['plan']],
        ]);

        return $import;
    }

    /**
     * Imports a checked file into a new draft version. The file is checked again first.
     */
    public function apply(ExcelImport $import): ExcelImport
    {
        $this->ensureNotImported($import);

        if ($import->status !== ImportStatus::Validated) {
            throw BusinessRuleException::make('IMPORT_NOT_VALIDATED');
        }

        $import = $this->check($import);

        if ($import->status !== ImportStatus::Validated) {
            throw BusinessRuleException::make('IMPORT_NOT_VALIDATED', 422, meta: ['report' => $this->publicReport($import)]);
        }

        return DB::transaction(function () use ($import): ExcelImport {
            $plan = $import->validation_report['plan'];
            $version = $this->applier->apply($plan, $import->course, __('imports.change_summary', ['id' => $import->id]));

            $import->update([
                'status' => ImportStatus::Imported,
                'course_id' => $version->course_id,
                'resulting_version_id' => $version->id,
            ]);

            Audit::record('import.applied', AuditCategory::Content, $import, $this->label($import->load('course')), [
                'version' => $version->version_number,
                'summary' => $import->validation_report['summary'] ?? [],
            ]);

            return $import;
        });
    }

    /**
     * Removes an import that was not used, with its file.
     */
    public function delete(ExcelImport $import): void
    {
        $this->ensureNotImported($import);

        DB::transaction(function () use ($import): void {
            $media = $import->file;
            Audit::record('import.deleted', AuditCategory::Content, null, $this->label($import));
            $import->delete();
            $this->media->delete($media);
        });
    }

    /**
     * The report as clients see it (without the internal plan).
     *
     * @return array<string, mixed>|null
     */
    public function publicReport(ExcelImport $import): ?array
    {
        $report = $import->validation_report;
        unset($report['plan']);

        return $report;
    }

    /**
     * @return array{report: array<string, mixed>, plan: array<string, mixed>}
     */
    private function run(ExcelImport $import): array
    {
        $media = $import->loadMissing('file')->file;
        $disk = Storage::disk($media->disk);
        $path = tempnam(sys_get_temp_dir(), 'import');

        try {
            $contents = $disk->exists($media->path) ? $disk->get($media->path) : null;

            if ($contents === null) {
                throw BusinessRuleException::make('IMPORT_FILE_MISSING', 410);
            }

            file_put_contents($path, $contents);

            return $this->validator->validateFile($path, $import->goal, $import->course()->first());
        } finally {
            @unlink($path);
        }
    }

    private function ensureNotImported(ExcelImport $import): void
    {
        if ($import->status === ImportStatus::Imported) {
            throw BusinessRuleException::make('IMPORT_ALREADY_APPLIED');
        }
    }

    private function label(ExcelImport $import): string
    {
        $name = $import->loadMissing('file')->file?->original_name ?? "#{$import->id}";

        return $import->course_id !== null ? $import->loadMissing('course')->course->code.' › '.$name : $name;
    }
}
