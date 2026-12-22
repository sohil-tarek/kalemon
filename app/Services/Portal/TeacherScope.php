<?php

namespace App\Services\Portal;

use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\TeacherPost;
use App\Models\TeacherSession;
use App\Models\TeacherTask;
use App\Models\TeacherThread;
use Illuminate\Database\Eloquent\Builder;

/**
 * The groups, students and records the logged-in teacher may see.
 */
class TeacherScope
{
    public function __construct(private SchoolContext $context) {}

    public function memberId(): int
    {
        return $this->context->member->id;
    }

    public function schoolId(): int
    {
        return $this->context->schoolId();
    }

    /**
     * @return Builder<LearnerGroup>
     */
    public function groups(): Builder
    {
        return LearnerGroup::query()
            ->open()
            ->where('institution_id', $this->schoolId())
            ->whereHas('teachers', fn (Builder $query) => $query->where('institution_members.id', $this->memberId()));
    }

    public function group(int|string $id): LearnerGroup
    {
        return $this->groups()->with(['course', 'learners'])->whereKey((int) $id)->firstOrFail();
    }

    public function student(LearnerGroup $group, int|string $studentId): Learner
    {
        return $group->learners()->where('learners.id', (int) $studentId)->firstOrFail();
    }

    public function task(int|string $id): TeacherTask
    {
        return TeacherTask::query()
            ->where('institution_id', $this->schoolId())
            ->whereIn('learner_group_id', $this->groups()->select('learner_groups.id'))
            ->whereKey((int) $id)
            ->firstOrFail();
    }

    public function session(int|string $id): TeacherSession
    {
        return TeacherSession::query()
            ->where('institution_id', $this->schoolId())
            ->whereIn('learner_group_id', $this->groups()->select('learner_groups.id'))
            ->whereKey((int) $id)
            ->firstOrFail();
    }

    public function post(int|string $id): TeacherPost
    {
        return TeacherPost::query()
            ->where('institution_id', $this->schoolId())
            ->where('author_member_id', $this->memberId())
            ->whereKey((int) $id)
            ->firstOrFail();
    }

    public function thread(int|string $id): TeacherThread
    {
        return TeacherThread::query()
            ->where('institution_id', $this->schoolId())
            ->where('teacher_member_id', $this->memberId())
            ->whereKey((int) $id)
            ->firstOrFail();
    }
}
