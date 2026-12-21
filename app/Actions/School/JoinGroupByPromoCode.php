<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionStatus;
use App\Enums\StudentSource;
use App\Exceptions\BusinessRuleException;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * A logged-in student enters a group's promo code and joins that group.
 * An independent learner also becomes a student of the group’s school, if a seat is free.
 */
class JoinGroupByPromoCode
{
    public function __construct(
        private ManageGroups $groups,
        private ManageStudents $students,
    ) {}

    public function handle(Learner $learner, string $code): LearnerGroup
    {
        $group = LearnerGroup::query()
            ->with('institution')
            ->where('promo_code', strtoupper(trim($code)))
            ->first();

        if ($group === null) {
            throw BusinessRuleException::make('PROMO_CODE_INVALID', 422);
        }

        if ($group->archived_at !== null) {
            throw BusinessRuleException::make('GROUP_ARCHIVED', 409);
        }

        $school = $group->institution;

        if ($school->status === InstitutionStatus::Suspended) {
            throw BusinessRuleException::make('SCHOOL_SUSPENDED', 403);
        }

        $courseOn = $school->courses()
            ->where('courses.id', $group->course_id)
            ->wherePivot('is_enabled', true)
            ->exists();

        if (! $courseOn) {
            throw BusinessRuleException::make('PROMO_CODE_COURSE_OFF', 409);
        }

        if ($learner->institution_id !== null && $learner->institution_id !== $school->id) {
            throw BusinessRuleException::make('PROMO_CODE_OTHER_SCHOOL', 409);
        }

        return DB::transaction(function () use ($learner, $group, $school): LearnerGroup {
            if ($learner->institution_id === null) {
                $this->students->ensureSeats($school, 1);
                $learner->update([
                    'institution_id' => $school->id,
                    'source' => StudentSource::PromoCode,
                    'country_code' => $learner->country_code ?? $school->country_code,
                ]);
            }

            $this->groups->addStudents($group, [$learner->id], $school);

            Audit::record('school.group_joined_by_promo', AuditCategory::Institutions, $group, $group->name, [
                'student_id' => $learner->id,
            ], $school->id);

            return $group->refresh()->load('institution');
        });
    }
}
