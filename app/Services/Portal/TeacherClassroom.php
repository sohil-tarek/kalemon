<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Http\Resources\ExamResource;
use App\Models\Axis;
use App\Models\Division;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\LessonElement;
use App\Models\OutcomeMastery;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use App\Models\UnitOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read models for the teacher screens: groups, curriculum, skill map, tasks and attendance.
 */
class TeacherClassroom
{
    /** @var array<string, string> */
    public const SKILLS = [
        'L' => 'listening',
        'P' => 'pronunciation',
        'R' => 'reading',
        'W' => 'writing',
        'I' => 'interaction',
        'T' => 'appreciation',
    ];

    public function __construct(private TeacherScope $scope) {}

    /**
     * @return array<string, mixed>
     */
    public function groupCard(LearnerGroup $group): array
    {
        $group->loadMissing(['course', 'learners']);
        $students = $group->learners;
        $next = TeacherSession::query()->where('learner_group_id', $group->id)->where('start_at', '>=', now())->orderBy('start_at')->first();
        $atRisk = $this->atRiskStudents($group)->count();
        $progress = $this->groupProgress($group);

        return [
            'name' => $group->name,
            'code' => $group->promo_code,
            'course_id' => $group->course_id,
            'course_name' => $group->course?->name,
            'mode' => $group->teaching_mode->portalValue(),
            'student_count' => $students->count(),
            'created_at' => $group->created_at?->toIso8601String(),
            'alert' => $atRisk > 0 ? ['kind' => 'at_risk', 'count' => $atRisk] : ['kind' => 'none', 'count' => 0],
            'next_session' => $next === null ? null : ['id' => $next->id, 'title' => $next->title, 'start_at' => $next->start_at->toIso8601String()],
            'current_position' => $progress['current_position'],
            'progress' => $progress['progress'],
            'logins' => $this->loginCounts($students),
        ];
    }

    /**
     * @return array{groups_count: int, students_count: int}
     */
    public function stats(): array
    {
        $groups = $this->scope->groups()->withCount('learners')->get();

        return [
            'groups_count' => $groups->count(),
            'students_count' => (int) $groups->sum('learners_count'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function students(LearnerGroup $group, ?string $search, ?string $presence): array
    {
        $rows = $group->learners()->with('user:id,last_active_at')->orderBy('learners.name')->get();

        return $rows
            ->filter(function (Learner $student) use ($search, $presence): bool {
                if ($search !== null && $search !== '' && ! str_contains(mb_strtolower($student->name), mb_strtolower($search))) {
                    return false;
                }
                $online = $this->isOnline($student);
                if ($presence === 'online' && ! $online) {
                    return false;
                }
                if ($presence === 'offline' && $online) {
                    return false;
                }

                return true;
            })
            ->map(fn (Learner $student): array => $this->studentRow($group, $student))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function studentRow(LearnerGroup $group, Learner $student): array
    {
        $seen = $student->last_active_at ?? $student->user?->last_active_at;

        return [
            'name' => $student->name,
            'joined_at' => $student->pivot?->created_at ?? $student->created_at?->toIso8601String(),
            'last_seen_at' => $seen?->toIso8601String(),
            'online' => $this->isOnline($student),
            'last_opened_item' => null,
            'group_id' => $group->id,
        ];
    }

    /**
     * @return list<array{student_id: int, online: bool}>
     */
    public function presence(LearnerGroup $group): array
    {
        return $group->learners()->with('user:id,last_active_at')->get()
            ->map(fn (Learner $student): array => ['student_id' => $student->id, 'online' => $this->isOnline($student)])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function skillMap(LearnerGroup $group, ?string $skill): array
    {
        $axes = Axis::query()->where('course_id', $group->course_id)->get()->keyBy('code');
        $outcomes = $this->outcomesBySkill($group);
        $students = $group->learners()->orderBy('name')->get();
        $mastery = OutcomeMastery::query()->whereIn('learner_id', $students->pluck('id'))->get()->groupBy('learner_id');
        $threshold = (float) $group->institution()->value('level_mastery_threshold') ?: 80;

        $rows = $students->map(function (Learner $student) use ($outcomes, $mastery, $threshold, $skill): array {
            $skills = [];
            foreach (self::SKILLS as $code => $key) {
                if ($skill !== null && $skill !== '' && $skill !== $key) {
                    continue;
                }
                $skills[$key] = $this->skillState($outcomes[$key] ?? [], $mastery->get($student->id, collect()), $threshold);
            }

            return ['id' => $student->id, 'name' => $student->name, 'skills' => $skills];
        })->values()->all();

        return [
            'skills' => array_values(self::SKILLS),
            'axes' => $axes->map(fn (Axis $axis): array => ['code' => $axis->code, 'name' => $axis->name, 'skill' => self::SKILLS[$axis->code] ?? null])->values()->all(),
            'students' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function curriculum(LearnerGroup $group): array
    {
        $versionId = $group->course?->published_version_id;
        $assigned = TeacherTask::query()->where('learner_group_id', $group->id)->get()->keyBy('item_id');
        $levels = [];
        $lessonsTotal = 0;
        $lessonsDone = 0;
        $unitsTotal = 0;
        $unitsDone = 0;

        if ($versionId !== null) {
            $divisionUids = $group->courseDivisions()->pluck('division_uid');
            $divisions = Division::query()
                ->where('course_version_id', $versionId)
                ->where('status', '!=', ContentStatus::Archived)
                ->when($divisionUids->isNotEmpty(), fn ($query) => $query->whereIn('uid', $divisionUids))
                ->orderBy('sort_order')
                ->with([
                    'units' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons.elements' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                ])
                ->get();

            $exams = Exam::query()->where('course_id', $group->course_id)->where('status', ContentStatus::Published)->get();

            foreach ($divisions as $division) {
                $units = [];
                foreach ($division->units as $unit) {
                    $unitsTotal++;
                    $lessons = [];
                    $unitLessonsDone = 0;
                    foreach ($unit->lessons as $lesson) {
                        $lessonsTotal++;
                        $items = $lesson->elements->map(fn (LessonElement $element): array => $this->curriculumItem($element->uid, $element->title, 'element', $assigned))->all();
                        $lessons[] = [
                            'id' => $lesson->uid,
                            'title' => $lesson->title,
                            'status' => 'upcoming',
                            'items' => $items,
                        ];
                    }
                    $unitTest = $exams->first(fn (Exam $exam): bool => $exam->scope === ExamScope::Unit && $exam->unit_uid === $unit->uid);
                    $units[] = [
                        'id' => $unit->uid,
                        'title' => $unit->title,
                        'unit_test' => $unitTest === null ? null : $this->curriculumItem('exam:'.$unitTest->id, $unitTest->title, 'exam', $assigned),
                        'exam' => ExamResource::summary($unitTest),
                        'lessons' => $lessons,
                        'lessons_done' => $unitLessonsDone,
                    ];
                }
                $levelTest = $exams->first(fn (Exam $exam): bool => $exam->scope === ExamScope::Division && $exam->division_uid === $division->uid);
                $levels[] = [
                    'id' => $division->uid,
                    'title' => $division->name,
                    'level_test' => $levelTest === null ? null : $this->curriculumItem('exam:'.$levelTest->id, $levelTest->title, 'exam', $assigned),
                    'exam' => ExamResource::summary($levelTest),
                    'units' => $units,
                ];
            }
        }

        $first = $levels[0]['units'][0]['lessons'][0] ?? null;

        return [
            'current_position' => [
                'level_id' => $levels[0]['id'] ?? null,
                'unit_id' => $levels[0]['units'][0]['id'] ?? null,
                'lesson_id' => $first['id'] ?? null,
                'label' => trim(($levels[0]['title'] ?? '').' · '.($levels[0]['units'][0]['title'] ?? '').' · '.($first['title'] ?? ''), ' ·'),
            ],
            'progress' => [
                'lessons_done' => $lessonsDone,
                'lessons_total' => $lessonsTotal,
                'units_done' => $unitsDone,
                'units_total' => $unitsTotal,
                'percent' => $lessonsTotal === 0 ? 0 : (int) round($lessonsDone * 100 / $lessonsTotal),
            ],
            'assigned_count' => $assigned->count(),
            'levels' => $levels,
        ];
    }

    /**
     * @return array{id: string, title: string, kind: string, task: array<string, mixed>|null}
     */
    public function curriculumItem(string $id, string $title, string $kind, Collection $assigned): array
    {
        $task = $assigned->get($id);

        return [
            'id' => $id,
            'title' => $title,
            'kind' => $kind,
            'task' => $task === null ? null : [
                'id' => $task->id,
                'start_at' => $task->start_at->toIso8601String(),
                'due_at' => $task->due_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function taskRow(TeacherTask $task): array
    {
        $task->loadMissing('group');
        $audience = $this->taskAudience($task);
        $done = $audience->filter(fn (Learner $student): bool => in_array($this->taskState($task, $student), ['done', 'done_late'], true))->count();

        return [
            'group_id' => $task->learner_group_id,
            'group_name' => $task->group?->name,
            'item_id' => $task->item_id,
            'title' => $task->title,
            'kind' => $task->kind,
            'audience' => $task->audience,
            'start_at' => $task->start_at->toIso8601String(),
            'due_at' => $task->due_at?->toIso8601String(),
            'stats' => ['done' => $done, 'total' => $audience->count()],
        ];
    }

    public function taskState(TeacherTask $task, Learner $student): string
    {
        $stored = TeacherTaskProgress::query()->where('teacher_task_id', $task->id)->where('learner_id', $student->id)->first();
        if ($stored !== null) {
            return $stored->state;
        }

        if ($task->item_kind === 'exam') {
            $examId = (int) str_replace('exam:', '', $task->item_id);
            $attempt = ExamAttempt::query()->where('exam_id', $examId)->where('learner_id', $student->id)->latest('id')->first();
            if ($attempt === null) {
                return 'not_started';
            }
            if ($attempt->submitted_at === null || $attempt->passed !== true) {
                return 'opened_incomplete';
            }
            $late = $task->due_at !== null && $attempt->submitted_at->gt($task->due_at);

            return $late ? 'done_late' : 'done';
        }

        return 'not_started';
    }

    /**
     * @return Collection<int, Learner>
     */
    public function taskAudience(TeacherTask $task): Collection
    {
        if ($task->audience === 'selected') {
            return $task->students()->get();
        }

        return $task->group()->first()?->learners()->get() ?? collect();
    }

    /**
     * @return array<string, mixed>
     */
    public function taskReport(LearnerGroup $group, ?string $from, ?string $to): array
    {
        $tasks = TeacherTask::query()->where('learner_group_id', $group->id)
            ->when($from, fn ($query) => $query->whereDate('start_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('start_at', '<=', $to))
            ->orderBy('start_at')
            ->get();
        $students = $group->learners()->orderBy('name')->get();

        return [
            'tasks' => $tasks->map(fn (TeacherTask $task): array => ['id' => $task->id, 'title' => $task->title])->all(),
            'rows' => $students->map(fn (Learner $student): array => [
                'student_id' => $student->id,
                'name' => $student->name,
                'cells' => $tasks->map(fn (TeacherTask $task): array => [
                    'task_id' => $task->id,
                    'state' => $this->taskAudience($task)->contains('id', $student->id) ? $this->taskState($task, $student) : null,
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionRow(TeacherSession $session): array
    {
        $session->loadMissing('group.course');

        return [
            'group_id' => $session->learner_group_id,
            'group_name' => $session->group?->name,
            'course_name' => $session->group?->course?->name,
            'title' => $session->title,
            'start_at' => $session->start_at->toIso8601String(),
            'end_at' => $session->end_at->toIso8601String(),
            'duration_min' => $session->start_at->diffInMinutes($session->end_at),
            'mode' => $session->mode,
            'room' => $session->room,
            'recorded' => $session->recorded,
            'join_url' => $session->join_url,
            'recording_url' => $session->recording_url,
            'series_id' => $session->series_id,
            'state' => $session->state(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attendance(TeacherSession $session): array
    {
        $marked = TeacherSessionAttendance::query()->where('teacher_session_id', $session->id)->get()->keyBy('learner_id');
        $group = $session->group()->with('learners')->first();

        return ($group?->learners ?? collect())->map(function (Learner $student) use ($marked): array {
            $row = $marked->get($student->id);

            return [
                'student_id' => $student->id,
                'name' => $student->name,
                'status' => $row?->status ?? 'absent',
                'note' => $row?->note,
                'watched_recording_at' => $row?->watched_recording_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function studentProfile(LearnerGroup $group, Learner $student): array
    {
        $student->loadMissing(['guardian', 'guardianLinks.guardian']);
        $link = $student->guardianLinks->first();
        $guardian = $student->guardian ?? $link?->guardian;
        $skills = $this->skillMap($group, null);
        $mine = collect($skills['students'])->firstWhere('id', $student->id);
        $enrollment = $student->enrollments()->where('course_id', $group->course_id)->first();

        return [
            'name' => $student->name,
            'group_id' => $group->id,
            'skills' => $mine['skills'] ?? [],
            'placement' => [
                'current' => $enrollment?->current_unit_uid,
                'origin' => $enrollment?->created_at?->toIso8601String(),
                'mode' => $group->teaching_mode->portalValue(),
            ],
            'guardian' => $guardian === null ? null : [
                'id' => $guardian->id,
                'name' => $guardian->name,
                'linked_at' => $link?->linked_at?->toIso8601String(),
                'locale' => $guardian->locale,
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function reports(Learner $student): array
    {
        return ExamAttempt::query()->where('learner_id', $student->id)->with('exam:id,title,scope')->latest('id')->get()
            ->map(fn (ExamAttempt $attempt): array => [
                'id' => $attempt->id,
                'title' => $attempt->exam?->title,
                'kind' => $attempt->exam?->scope?->value,
                'date' => $attempt->submitted_at?->toIso8601String() ?? $attempt->started_at?->toIso8601String(),
                'score' => $attempt->score,
                'passed' => $attempt->passed,
            ])->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function submissionReport(ExamAttempt $attempt): array
    {
        $attempt->load(['answers.question', 'exam']);

        return [
            'exam' => $attempt->exam?->title,
            'score' => $attempt->score,
            'questions' => $attempt->answers->map(fn ($answer): array => [
                'question_id' => $answer->question_id,
                'prompt' => $answer->question?->prompt ?? $answer->question?->text,
                'answer' => $answer->answer,
                'is_correct' => $answer->is_correct,
            ])->all(),
        ];
    }

    /**
     * @return Collection<int, Learner>
     */
    public function atRiskStudents(?LearnerGroup $group = null): Collection
    {
        return $this->atRiskDetails($group)->map(fn (array $row): Learner => $row['student'])->values();
    }

    /**
     * @return Collection<int, array{student: Learner, keys: list<string>, reasons: list<string>}>
     */
    public function atRiskDetails(?LearnerGroup $group = null): Collection
    {
        $groups = $group === null ? $this->scope->groups()->with('learners')->get() : collect([$group->loadMissing('learners')]);
        $ids = $groups->flatMap(fn (LearnerGroup $item) => $item->learners->pluck('id'))->unique();
        $failed = ExamAttempt::query()->whereIn('learner_id', $ids)->where('passed', false)->where('submitted_at', '>=', now()->subDays(14))->pluck('learner_id')->unique();
        $absent = TeacherSessionAttendance::query()->whereIn('learner_id', $ids)->where('status', 'absent')->where('created_at', '>=', now()->subDays(30))
            ->select('learner_id', DB::raw('count(*) as total'))->groupBy('learner_id')->having('total', '>=', 2)->pluck('learner_id');
        $openTasks = TeacherTask::query()->whereIn('learner_group_id', $groups->pluck('id'))->where('start_at', '<=', now())->get();
        $openIds = collect();
        foreach ($openTasks as $task) {
            foreach ($this->taskAudience($task) as $student) {
                if (! in_array($this->taskState($task, $student), ['done', 'done_late'], true)) {
                    $openIds->push($student->id);
                }
            }
        }
        $openIds = $openIds->unique();

        $labels = [
            'failed_attempts' => 'محاولات فاشلة',
            'open_tasks' => 'مهام مفتوحة',
            'repeated_absence' => 'غياب متكرر',
        ];

        return Learner::query()->whereIn('id', $failed->merge($absent)->merge($openIds)->unique())->get()
            ->map(function (Learner $student) use ($failed, $absent, $openIds, $labels): array {
                $keys = [];
                if ($failed->contains($student->id)) {
                    $keys[] = 'failed_attempts';
                }
                if ($openIds->contains($student->id)) {
                    $keys[] = 'open_tasks';
                }
                if ($absent->contains($student->id)) {
                    $keys[] = 'repeated_absence';
                }

                return [
                    'student' => $student,
                    'keys' => $keys,
                    'reasons' => array_map(fn (string $key): string => $labels[$key], $keys),
                ];
            })->values();
    }

    public function isOnline(Learner $student): bool
    {
        $seen = $student->last_active_at ?? $student->user?->last_active_at;

        return $seen !== null && $seen->gte(now()->subMinutes(5));
    }

    /**
     * @param  Collection<int, Learner>  $students
     * @return array{today: int, week: int, month: int}
     */
    private function loginCounts(Collection $students): array
    {
        return [
            'today' => $students->filter(fn (Learner $student): bool => $student->last_active_at?->isToday() ?? false)->count(),
            'week' => $students->filter(fn (Learner $student): bool => $student->last_active_at?->gte(now()->subDays(7)) ?? false)->count(),
            'month' => $students->filter(fn (Learner $student): bool => $student->last_active_at?->gte(now()->subDays(30)) ?? false)->count(),
        ];
    }

    /**
     * @return array{current_position: array<string, mixed>, progress: array<string, mixed>}
     */
    private function groupProgress(LearnerGroup $group): array
    {
        $curriculum = $this->curriculum($group);

        return [
            'current_position' => $curriculum['current_position'],
            'progress' => $curriculum['progress'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function outcomesBySkill(LearnerGroup $group): array
    {
        $versionId = $group->course?->published_version_id;
        if ($versionId === null) {
            return [];
        }

        $rows = UnitOutcome::query()
            ->where('course_version_id', $versionId)
            ->where('status', '!=', ContentStatus::Archived)
            ->with('axis:id,code')
            ->get();

        $map = [];
        foreach ($rows as $outcome) {
            $skill = self::SKILLS[$outcome->axis?->code] ?? null;
            if ($skill !== null) {
                $map[$skill][] = $outcome->uid;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $uids
     * @param  Collection<int, OutcomeMastery>  $rows
     */
    private function skillState(array $uids, Collection $rows, float $threshold): string
    {
        if ($uids === []) {
            return 'not_started';
        }

        $values = $rows->whereIn('unit_outcome_uid', $uids)->pluck('mastery_level');
        if ($values->isEmpty()) {
            return 'not_started';
        }

        $average = (float) $values->avg();
        if ($average >= min(100, $threshold + 15)) {
            return 'exceeded';
        }
        if ($average >= $threshold) {
            return 'mastered';
        }

        return 'working';
    }

    public function findItem(LearnerGroup $group, string $itemId): ?array
    {
        if (str_starts_with($itemId, 'exam:')) {
            $exam = Exam::query()->where('course_id', $group->course_id)->whereKey((int) substr($itemId, 5))->first();

            return $exam === null ? null : ['id' => $itemId, 'kind' => 'exam', 'title' => $exam->title];
        }

        $versionId = $group->course?->published_version_id;
        $element = LessonElement::query()->where('course_version_id', $versionId)->where('uid', $itemId)->first();

        return $element === null ? null : ['id' => $element->uid, 'kind' => 'element', 'title' => $element->title];
    }

    public function weekBounds(?string $from, ?string $to): array
    {
        return [
            $from ?: now()->startOfWeek(Carbon::SUNDAY)->toDateString(),
            $to ?: now()->endOfWeek(Carbon::SATURDAY)->toDateString(),
        ];
    }
}
