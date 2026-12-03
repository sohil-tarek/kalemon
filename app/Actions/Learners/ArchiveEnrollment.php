<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Takes a learner out of a course. Progress is archived, never deleted.
 */
class ArchiveEnrollment
{
    public function handle(Enrollment $enrollment): Enrollment
    {
        return DB::transaction(function () use ($enrollment): Enrollment {
            $enrollment->update(['status' => EnrollmentStatus::Archived, 'archived_at' => now()]);

            Audit::record('learner.unenrolled', AuditCategory::Access, $enrollment->learner, "{$enrollment->learner->name} › {$enrollment->course->name}", [
                'course_id' => $enrollment->course_id,
                'progress_percent' => (float) $enrollment->progress_percent,
            ]);

            return $enrollment;
        });
    }
}
