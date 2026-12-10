<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\InstitutionStatus;
use App\Models\Course;
use App\Models\Institution;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The "New institution" wizard (5 steps) in one transaction: the school, its seats and
 * contract, an optional trial, the courses switched on, and the first school admin.
 */
class CreateInstitution
{
    public function __construct(
        private EnableInstitutionCourse $enableCourse,
        private InviteSchoolAdmin $inviteSchoolAdmin,
    ) {}

    /**
     * @param  array{name: string, country_code: string, timezone: string, student_seats: int, teacher_seats: int,
     *     contract_start?: string|null, contract_end?: string|null, trial_days?: int|null,
     *     course_ids?: list<int>, school_admin: array{name: string, email: string}}  $data
     */
    public function handle(array $data): Institution
    {
        return DB::transaction(function () use ($data): Institution {
            $trialDays = $data['trial_days'] ?? null;

            $institution = Institution::query()->create([
                'name' => $data['name'],
                'country_code' => $data['country_code'],
                'timezone' => $data['timezone'],
                'status' => $trialDays ? InstitutionStatus::Trial : InstitutionStatus::Active,
                'trial_ends_at' => $trialDays ? now()->addDays($trialDays)->toDateString() : null,
                'student_seats' => $data['student_seats'],
                'teacher_seats' => $data['teacher_seats'],
                'staff_seats' => $data['staff_seats'] ?? 5,
                'contract_start' => $data['contract_start'] ?? null,
                'contract_end' => $data['contract_end'] ?? null,
                'created_by' => request()->user()?->getKey(),
            ]);

            Audit::record('institution.created', AuditCategory::Institutions, $institution, $institution->name, [
                'trial_days' => $trialDays,
                'student_seats' => $institution->student_seats,
                'teacher_seats' => $institution->teacher_seats,
                'staff_seats' => $institution->staff_seats,
            ]);

            foreach (Course::query()->whereKey($data['course_ids'] ?? [])->get() as $course) {
                $this->enableCourse->handle($institution, $course);
            }

            $this->inviteSchoolAdmin->handle($institution, $data['school_admin']['name'], $data['school_admin']['email']);

            return $institution;
        });
    }
}
