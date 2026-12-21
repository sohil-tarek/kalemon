<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\GroupDuration;
use App\Enums\GroupTeacherRole;
use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use App\Services\Portal\TeacherGradingHook;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Class groups of a school (school portal · /school/groups). A group brings the students of ONE
 * course together under a lead teacher (and at most one assistant) and a learning mode.
 *
 * - One group per course per student: adding a student moves them out of their other group of
 *   the same course (in one transaction, audited).
 * - The lead teacher is required when creating; it may be removed later (status needs_teacher).
 * - Archiving and deleting take the students out of the group (they become «بلا مجموعة» in that
 *   course); their course progress is kept. Teachers stay on an archived group for the record.
 * - Temporary groups are archived automatically after `expires_at` (groups:archive-expired).
 *
 * This is the single place that assigns teachers to groups: the groups page and the teachers
 * page (bulk assign) both call assignTeacher().
 */
class ManageGroups
{
    public function __construct(private TeacherGradingHook $grading) {}

    /**
     * @param  array<string, mixed>  $data  course_id, name, teaching_mode, lead_teacher_id, assistant_teacher_id?, student_ids?, duration_type?, expires_at?
     * @return array{group: LearnerGroup, added: int, moved: list<array{student_id: int, from_group_id: int}>}
     */
    public function create(Institution $school, array $data): array
    {
        return DB::transaction(function () use ($school, $data): array {
            $grades = $data['grade_levels'] ?? (isset($data['grade_level']) && $data['grade_level'] !== null ? [(int) $data['grade_level']] : []);

            $group = $school->groups()->create([
                'course_id' => $data['course_id'],
                'name' => $data['name'],
                'teaching_mode' => $data['teaching_mode'],
                'grade_level' => $grades === [] ? null : min($grades),
                'duration_type' => $data['duration_type'] ?? GroupDuration::Permanent,
                'expires_at' => ($data['duration_type'] ?? null) === GroupDuration::Temporary ? $data['expires_at'] : null,
                'created_by' => request()->user()?->getKey(),
            ]);
            $group->syncGrades($grades);
            $group->syncDivisions($data['division_uids'] ?? []);

            $this->setTeacher($group, $data['lead_teacher_id'], GroupTeacherRole::Lead);
            if (! empty($data['assistant_teacher_id'])) {
                $this->setTeacher($group, $data['assistant_teacher_id'], GroupTeacherRole::Assistant);
            }

            Audit::record('school.group_created', AuditCategory::Institutions, $group, $group->name, [
                'course_id' => $group->course_id,
                'teaching_mode' => $group->teaching_mode->value,
                'lead_teacher_id' => $data['lead_teacher_id'],
                'assistant_teacher_id' => $data['assistant_teacher_id'] ?? null,
                'duration_type' => $group->duration_type->value,
                'expires_at' => $group->expires_at?->toDateString(),
            ], $school->id);

            $summary = $this->addStudents($group, $data['student_ids'] ?? [], $school);

            return ['group' => $group, ...$summary];
        });
    }

    /**
     * Partial change. `lead_teacher_id: null` leaves the group without a teacher (needs_teacher).
     * `student_ids` replaces the students (added ones are moved from their other group of the course).
     *
     * @param  array<string, mixed>  $data
     * @return array{group: LearnerGroup, added: int, moved: list<array{student_id: int, from_group_id: int}>}
     */
    public function update(LearnerGroup $group, array $data, Institution $school): array
    {
        $this->ensureOpen($group);

        if (isset($data['course_id']) && (int) $data['course_id'] !== $group->course_id && $group->learners()->exists()) {
            throw BusinessRuleException::make('GROUP_COURSE_LOCKED', 409);
        }

        return DB::transaction(function () use ($group, $data, $school): array {
            $group->fill(array_intersect_key($data, array_flip(['course_id', 'name', 'teaching_mode', 'duration_type', 'expires_at'])));
            if (array_key_exists('grade_levels', $data)) {
                $group->syncGrades($data['grade_levels']);
            }
            if (array_key_exists('division_uids', $data)) {
                $group->syncDivisions($data['division_uids']);
            } elseif ($group->isDirty('course_id')) {
                $group->syncDivisions([]);
            }
            if ($group->duration_type === GroupDuration::Permanent) {
                $group->expires_at = null;
            }
            $changed = array_keys($group->getDirty());
            if (array_key_exists('grade_levels', $data)) {
                $changed[] = 'grade_levels';
            }
            if (array_key_exists('division_uids', $data)) {
                $changed[] = 'division_uids';
            }
            $group->save();

            foreach (['lead_teacher_id' => GroupTeacherRole::Lead, 'assistant_teacher_id' => GroupTeacherRole::Assistant] as $key => $role) {
                if (array_key_exists($key, $data)) {
                    $before = $group->teachers()->wherePivot('role', $role->value)->value('institution_members.id');
                    if ($before !== ($data[$key] === null ? null : (int) $data[$key])) {
                        $data[$key] === null ? $this->removeTeacher($group, $role) : $this->setTeacher($group, (int) $data[$key], $role);
                        Audit::record('school.group_teacher_changed', AuditCategory::Institutions, $group, $group->name, [
                            'role' => $role->value,
                            'before' => $before,
                            'after' => $data[$key] === null ? null : (int) $data[$key],
                        ], $school->id);
                    }
                }
            }

            $summary = ['added' => 0, 'moved' => []];
            if (array_key_exists('student_ids', $data)) {
                $keep = array_map('intval', $data['student_ids']);
                $removed = $group->learners()->whereNotIn('learners.id', $keep)->pluck('learners.id')->all();
                if ($removed !== []) {
                    $group->learners()->detach($removed);
                    $changed[] = 'students';
                }
                $summary = $this->addStudents($group, $keep, $school);
            }

            if ($changed !== []) {
                Audit::record('school.group_updated', AuditCategory::Institutions, $group, $group->name, ['changed' => $changed], $school->id);
            }

            return ['group' => $group->refresh(), ...$summary];
        });
    }

    /**
     * Adds students; any of them in another open group of the same course is moved from it.
     *
     * @param  list<int>  $studentIds
     * @return array{added: int, moved: list<array{student_id: int, from_group_id: int}>}
     */
    public function addStudents(LearnerGroup $group, array $studentIds, Institution $school): array
    {
        $current = $group->learners()->pluck('learners.id')->all();
        $new = array_values(array_diff(array_map('intval', $studentIds), $current));

        if ($new === []) {
            return ['added' => 0, 'moved' => []];
        }

        $moved = DB::table('learner_group_learner')
            ->join('learner_groups', 'learner_groups.id', '=', 'learner_group_learner.learner_group_id')
            ->whereIn('learner_group_learner.learner_id', $new)
            ->where('learner_groups.course_id', $group->course_id)
            ->where('learner_groups.id', '!=', $group->id)
            ->get(['learner_group_learner.learner_id as student_id', 'learner_groups.id as from_group_id'])
            ->map(fn ($row): array => ['student_id' => (int) $row->student_id, 'from_group_id' => (int) $row->from_group_id])
            ->all();

        foreach ($moved as $move) {
            DB::table('learner_group_learner')->where('learner_group_id', $move['from_group_id'])->where('learner_id', $move['student_id'])->delete();
        }

        $group->learners()->syncWithoutDetaching($new);

        Audit::record('school.group_students_added', AuditCategory::Institutions, $group, $group->name, [
            'student_ids' => $new,
            'moved' => $moved,
        ], $school->id);

        return ['added' => count($new), 'moved' => $moved];
    }

    /**
     * Makes the teacher the group's lead or assistant (replacing whoever had that role). Used by
     * the groups page and by the teachers page's bulk "assign to group".
     */
    public function assignTeacher(LearnerGroup $group, InstitutionMember $teacher, GroupTeacherRole $role, Institution $school): void
    {
        $this->ensureOpen($group);

        DB::transaction(function () use ($group, $teacher, $role, $school): void {
            $before = $group->teachers()->wherePivot('role', $role->value)->value('institution_members.id');
            $this->setTeacher($group, $teacher->id, $role);

            Audit::record('school.group_teacher_changed', AuditCategory::Institutions, $group, $group->name, [
                'role' => $role->value,
                'before' => $before,
                'after' => $teacher->id,
            ], $school->id);
        });
    }

    /**
     * Students leave the group («بلا مجموعة» in that course, progress kept). Teachers stay for the record.
     */
    public function archive(LearnerGroup $group, ?Institution $school = null, string $reason = 'manual'): LearnerGroup
    {
        if ($group->archived_at !== null) {
            return $group;
        }

        return DB::transaction(function () use ($group, $school, $reason): LearnerGroup {
            $students = $group->learners()->pluck('learners.id')->all();
            $group->learners()->detach();
            $group->update(['archived_at' => now()]);

            Audit::record('school.group_archived', AuditCategory::Institutions, $group, $group->name, [
                'reason' => $reason,
                'removed_student_ids' => $students,
            ], $school?->id ?? $group->institution_id);

            return $group;
        });
    }

    /**
     * Back to the list, without students. An expired temporary group needs a new `expires_at`
     * (or to become permanent) — otherwise GROUP_EXPIRED.
     *
     * @param  array{duration_type?: GroupDuration, expires_at?: string|null}  $data
     */
    public function unarchive(LearnerGroup $group, array $data, Institution $school): LearnerGroup
    {
        if ($group->archived_at === null) {
            return $group;
        }

        $group->fill(array_intersect_key($data, array_flip(['duration_type', 'expires_at'])));
        if ($group->duration_type === GroupDuration::Permanent) {
            $group->expires_at = null;
        }

        if ($group->duration_type === GroupDuration::Temporary && ($group->expires_at === null || $group->expires_at->lt(today()))) {
            throw BusinessRuleException::make('GROUP_EXPIRED', 409);
        }

        return DB::transaction(function () use ($group, $school): LearnerGroup {
            $group->archived_at = null;
            $group->save();
            Audit::record('school.group_unarchived', AuditCategory::Institutions, $group, $group->name, [], $school->id);

            return $group;
        });
    }

    /**
     * Deletes the group; its students become «بلا مجموعة» in that course (progress kept).
     */
    public function delete(LearnerGroup $group, Institution $school): void
    {
        DB::transaction(function () use ($group, $school): void {
            $students = $group->learners()->pluck('learners.id')->all();
            $teachers = $group->teachers()->get();

            Audit::record('school.group_deleted', AuditCategory::Institutions, null, $group->name, [
                'group_id' => $group->id,
                'course_id' => $group->course_id,
                'removed_student_ids' => $students,
            ], $school->id);

            $group->learners()->detach();
            $group->teachers()->detach();
            $group->delete();

            foreach ($teachers as $teacher) {
                $this->grading->teacherGroupsChanged($teacher, $teacher->groups()->pluck('learner_groups.id')->all());
            }
        });
    }

    /**
     * Archives temporary groups whose `expires_at` has passed (run daily by the scheduler).
     */
    public function archiveExpired(): int
    {
        $count = 0;

        LearnerGroup::query()->open()
            ->where('duration_type', GroupDuration::Temporary)
            ->whereDate('expires_at', '<', today())
            ->each(function (LearnerGroup $group) use (&$count): void {
                $this->archive($group, null, 'expired');
                $count++;
            });

        return $count;
    }

    /**
     * A teacher who may be put on a group: a teacher of this school, not disabled (an account that
     * never logged in is fine).
     */
    public static function usableTeacher(int $schoolId, int $memberId): ?InstitutionMember
    {
        return InstitutionMember::query()
            ->where('institution_id', $schoolId)
            ->where('role', InstitutionRole::Teacher)
            ->where('status', '!=', UserStatus::Suspended)
            ->find($memberId);
    }

    private function ensureOpen(LearnerGroup $group): void
    {
        if ($group->archived_at !== null) {
            throw BusinessRuleException::make('GROUP_ARCHIVED', 409);
        }
    }

    private function setTeacher(LearnerGroup $group, int $memberId, GroupTeacherRole $role): void
    {
        $previous = $group->teachers()->wherePivot('role', $role->value)->get();
        $group->teachers()->wherePivot('role', $role->value)->detach();
        // The same teacher cannot be both lead and assistant: taking one role drops the other.
        $group->teachers()->detach($memberId);
        $group->teachers()->attach($memberId, ['role' => $role->value]);

        $teacher = InstitutionMember::query()->find($memberId);
        $teacher?->courses()->syncWithoutDetaching([$group->course_id]);

        foreach ($previous->push($teacher)->filter() as $changed) {
            $this->grading->teacherGroupsChanged($changed, $changed->groups()->pluck('learner_groups.id')->all());
        }
    }

    private function removeTeacher(LearnerGroup $group, GroupTeacherRole $role): void
    {
        $previous = $group->teachers()->wherePivot('role', $role->value)->get();
        $group->teachers()->wherePivot('role', $role->value)->detach();

        foreach ($previous as $teacher) {
            $this->grading->teacherGroupsChanged($teacher, $teacher->groups()->pluck('learner_groups.id')->all());
        }
    }
}
