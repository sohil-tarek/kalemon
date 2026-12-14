<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Models\Institution;
use App\Models\ReportSchedule;
use App\Services\Portal\SchoolSettingsView;
use App\Support\Audit;
use App\Support\CertificateTemplate;
use App\Support\SchoolLogo;
use Illuminate\Support\Facades\DB;

/**
 * Saves the school identity form and the logo. Seats and email are never written here.
 */
class UpdateSchoolSettings
{
    public function __construct(private SchoolSettingsView $view) {}

    /**
     * @param  array{nameAr?: string, nameEn?: ?string, timezone?: string}  $input
     * @return array<string, mixed>
     */
    public function update(Institution $school, array $input): array
    {
        return DB::transaction(function () use ($school, $input): array {
            $before = ['nameAr' => $school->name, 'nameEn' => $school->name_en, 'timezone' => $school->timezone];
            $changes = [];

            if (array_key_exists('nameAr', $input) && $input['nameAr'] !== $school->name) {
                $changes[] = ['field' => 'nameAr', 'old' => $school->name, 'new' => $input['nameAr']];
                CertificateTemplate::renameSchool($school, $school->name, $input['nameAr']);
                $school->name = $input['nameAr'];
            }

            if (array_key_exists('nameEn', $input) && $input['nameEn'] !== $school->name_en) {
                $changes[] = ['field' => 'nameEn', 'old' => $school->name_en, 'new' => $input['nameEn']];
                $school->name_en = $input['nameEn'];
            }

            if (array_key_exists('timezone', $input) && $input['timezone'] !== $school->timezone) {
                $changes[] = ['field' => 'timezone', 'old' => $school->timezone, 'new' => $input['timezone']];
                $school->timezone = $input['timezone'];
            }

            if ($changes !== []) {
                $school->settings_version = (int) $school->settings_version + 1;
                $school->save();

                if ($before['timezone'] !== $school->timezone) {
                    $this->reschedule($school);
                }

                Audit::record('school.settings_updated', AuditCategory::Institutions, $school, $school->name, [
                    'changes' => $changes,
                ], $school->id);
            }

            return $this->view->identity($school->refresh());
        });
    }

    /**
     * @param  array{disk: string, path: string, fileName: string, sizeBytes: int}  $stored
     * @return array{url: ?string, fileName: ?string, sizeBytes: ?int, initial: string}
     */
    public function replaceLogo(Institution $school, array $stored): array
    {
        $previous = ['disk' => $school->logo_disk, 'path' => $school->logo_path, 'fileName' => $school->logo_file_name];

        DB::transaction(function () use ($school, $stored, $previous): void {
            $school->fill([
                'logo_disk' => $stored['disk'],
                'logo_path' => $stored['path'],
                'logo_file_name' => $stored['fileName'],
                'logo_size_bytes' => $stored['sizeBytes'],
                'settings_version' => (int) $school->settings_version + 1,
            ])->save();

            Audit::record('school.settings_logo_uploaded', AuditCategory::Institutions, $school, $school->name, [
                'changes' => [['field' => 'logo', 'old' => $previous['fileName'], 'new' => $stored['fileName']]],
            ], $school->id);
        });

        SchoolLogo::delete($previous['disk'], $previous['path']);

        return SchoolLogo::present($school->refresh());
    }

    /**
     * @return array{url: ?string, fileName: ?string, sizeBytes: ?int, initial: string}
     */
    public function removeLogo(Institution $school): array
    {
        $previous = ['disk' => $school->logo_disk, 'path' => $school->logo_path, 'fileName' => $school->logo_file_name];

        if ($previous['path'] !== null) {
            DB::transaction(function () use ($school, $previous): void {
                $school->fill([
                    'logo_disk' => null,
                    'logo_path' => null,
                    'logo_file_name' => null,
                    'logo_size_bytes' => null,
                    'settings_version' => (int) $school->settings_version + 1,
                ])->save();

                Audit::record('school.settings_logo_removed', AuditCategory::Institutions, $school, $school->name, [
                    'changes' => [['field' => 'logo', 'old' => $previous['fileName'], 'new' => null]],
                ], $school->id);
            });

            SchoolLogo::delete($previous['disk'], $previous['path']);
        }

        return SchoolLogo::present($school->refresh());
    }

    private function reschedule(Institution $school): void
    {
        ReportSchedule::query()->where('institution_id', $school->id)->orderBy('id')->each(function (ReportSchedule $schedule) use ($school): void {
            $schedule->next_run_at = ManageReportSchedules::nextRun($schedule, $school);
            $schedule->save();
        });
    }
}
