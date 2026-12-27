<?php

namespace App\Actions\Assessment;

use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Services\Assessment\ExamReadiness;
use App\Support\Audit;
use App\Support\CourseContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exams (الاختبارات): lesson ("اختبر نفسك"), unit and division exams drawn from the bank —
 * automatically by outcome quotas, or from a manual pick (rule 16).
 * A division keeps at most one division exam, and a unit keeps at most one unit exam.
 */
class ManageExams
{
    private const SETTINGS = ['title', 'pass_threshold', 'max_attempts', 'time_limit_minutes', 'shuffle_questions', 'counts_toward_mastery'];

    public function __construct(private ExamReadiness $readiness) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Course $course, array $data): Exam
    {
        return DB::transaction(function () use ($course, $data): Exam {
            $scope = ExamScope::from($data['scope']);
            $uids = $this->scopeUids($course, $scope, $data);
            $this->ensureSingleScopeExam($course, $scope, $uids);

            $exam = $course->exams()->create([
                ...array_intersect_key($data, array_flip(self::SETTINGS)),
                ...$uids,
                'scope' => $scope,
                'selection_method' => $data['selection_method'],
                'status' => ContentStatus::Draft,
                'created_by' => request()->user()?->getKey(),
            ]);

            $this->syncSelection($exam, $data);
            Audit::record('exam.created', AuditCategory::Content, $exam, $exam->title);

            return $exam;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(Exam $exam, array $changes): Exam
    {
        if ($exam->status !== ContentStatus::Draft && array_intersect(array_keys($changes), ['scope', 'selection_method', 'quotas', 'question_ids']) !== []) {
            throw BusinessRuleException::make('EXAM_NOT_EDITABLE');
        }

        return DB::transaction(function () use ($exam, $changes): Exam {
            $exam->fill(array_intersect_key($changes, array_flip([...self::SETTINGS, 'selection_method'])));

            if (isset($changes['scope'])) {
                $scope = ExamScope::from($changes['scope']);
                $uids = $this->scopeUids($exam->course, $scope, $changes);
                $this->ensureSingleScopeExam($exam->course, $scope, $uids, $exam->id);
                $exam->fill([...$uids, 'scope' => $scope]);
            }

            $exam->save();

            if (array_key_exists('quotas', $changes) || array_key_exists('question_ids', $changes) || isset($changes['selection_method'])) {
                $this->syncSelection($exam, $changes);
            }

            Audit::record('exam.updated', AuditCategory::Content, $exam, $exam->title, ['fields' => array_keys($changes)]);

            return $exam;
        });
    }

    /**
     * Copies an exam with its selection as a new draft ("نسخ").
     */
    public function duplicate(Exam $exam): Exam
    {
        $this->ensureSingleScopeExam($exam->course, $exam->scope, [
            'division_uid' => $exam->division_uid,
            'unit_uid' => $exam->unit_uid,
            'lesson_uid' => $exam->lesson_uid,
        ]);

        return DB::transaction(function () use ($exam): Exam {
            $copy = $exam->replicate(['status']);
            $copy->fill([
                'title' => $exam->title.' ('.__('assessment.copy').')',
                'status' => ContentStatus::Draft,
                'duplicated_from_id' => $exam->id,
                'created_by' => request()->user()?->getKey(),
            ])->save();

            foreach ($exam->quotas()->get() as $quota) {
                $copy->quotas()->create($quota->only(['unit_outcome_uid', 'question_count']));
            }

            $copy->questions()->sync($exam->questions()->get()->mapWithKeys(fn (Question $question): array => [$question->id => ['sort_order' => $question->pivot->sort_order]])->all());

            Audit::record('exam.duplicated', AuditCategory::Content, $copy, $copy->title, ['from' => $exam->id]);

            return $copy;
        });
    }

    /**
     * Publishes the exam once the bank is ready (BANK_NOT_READY otherwise, with the details).
     */
    public function publish(Exam $exam): Exam
    {
        $readiness = $this->readiness->check($exam);

        if (! $readiness['ready']) {
            throw BusinessRuleException::make('BANK_NOT_READY', meta: ['readiness' => $readiness]);
        }

        return $this->setStatus($exam, ContentStatus::Published, 'exam.published');
    }

    public function archive(Exam $exam): Exam
    {
        return $this->setStatus($exam, ContentStatus::Archived, 'exam.archived');
    }

    /**
     * Back from published to draft (إلغاء النشر), so its questions and scope can be edited again.
     * Not possible once learners have attempted it.
     */
    public function unpublish(Exam $exam): Exam
    {
        if ($exam->status !== ContentStatus::Published) {
            throw BusinessRuleException::make('EXAM_NOT_PUBLISHED');
        }

        if ($exam->attempts()->exists()) {
            throw BusinessRuleException::make('EXAM_IN_USE', meta: ['reasons' => ['exam_attempts']]);
        }

        return $this->setStatus($exam, ContentStatus::Draft, 'exam.unpublished');
    }

    /**
     * Deletes an exam in any status, unless learners attempted it or a lesson element
     * ("اختبر نفسك") uses it — EXAM_IN_USE with the reasons; archive or unlink it instead.
     */
    public function delete(Exam $exam): void
    {
        $reasons = array_keys(array_filter([
            'exam_attempts' => $exam->attempts()->exists(),
            'lesson_elements' => LessonElement::query()->where('exam_id', $exam->id)->exists(),
        ]));

        if ($reasons !== []) {
            throw BusinessRuleException::make('EXAM_IN_USE', meta: ['reasons' => $reasons]);
        }

        DB::transaction(function () use ($exam): void {
            Audit::record('exam.deleted', AuditCategory::Content, $exam->course, $exam->title);
            Exam::query()->where('duplicated_from_id', $exam->id)->update(['duplicated_from_id' => null]);
            $exam->questions()->detach();
            $exam->quotas()->delete();
            $exam->delete();
        });
    }

    /**
     * Unit outcomes an exam with this scope may draw from.
     *
     * @return list<string>
     */
    public function outcomeUidsInScope(Exam $exam): array
    {
        $course = $exam->course;

        $outcomes = match ($exam->scope) {
            ExamScope::Lesson => ($lesson = CourseContent::find($course, Lesson::class, $exam->lesson_uid))
                ? UnitOutcome::query()->whereIn('id', $lesson->outcomes()->select('unit_outcome_id'))
                : null,
            ExamScope::Unit => ($unit = CourseContent::find($course, Unit::class, $exam->unit_uid))
                ? $unit->outcomes()->getQuery()
                : null,
            ExamScope::Division => ($division = CourseContent::find($course, Division::class, $exam->division_uid))
                ? UnitOutcome::query()->whereIn('unit_id', $division->units()->select('id'))
                : null,
        };

        return $outcomes?->pluck('uid')->all() ?? [];
    }

    /**
     * A division keeps at most one division exam, and a unit keeps at most one unit exam.
     * Archived exams still occupy the slot. Lesson exams are not limited.
     *
     * @param  array{division_uid: string|null, unit_uid: string|null, lesson_uid: string|null}  $uids
     */
    private function ensureSingleScopeExam(Course $course, ExamScope $scope, array $uids, ?int $exceptId = null): void
    {
        if ($scope === ExamScope::Lesson) {
            return;
        }

        $query = Exam::query()
            ->where('course_id', $course->id)
            ->where('scope', $scope)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId));

        $taken = $scope === ExamScope::Unit
            ? $query->where('unit_uid', $uids['unit_uid'])->exists()
            : $query->where('division_uid', $uids['division_uid'])->exists();

        if ($taken) {
            throw BusinessRuleException::make($scope === ExamScope::Unit ? 'UNIT_EXAM_EXISTS' : 'DIVISION_EXAM_EXISTS');
        }
    }

    /**
     * The scope's uid plus the uids above it (a unit exam also records its division).
     *
     * @param  array<string, mixed>  $data
     * @return array{division_uid: string|null, unit_uid: string|null, lesson_uid: string|null}
     */
    private function scopeUids(Course $course, ExamScope $scope, array $data): array
    {
        $field = $scope->value.'_uid';
        $model = match ($scope) {
            ExamScope::Lesson => Lesson::class,
            ExamScope::Unit => Unit::class,
            ExamScope::Division => Division::class,
        };

        $row = CourseContent::find($course, $model, $data[$field] ?? null)
            ?? throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => $field])]);

        return match ($scope) {
            ExamScope::Lesson => ['lesson_uid' => $row->uid, 'unit_uid' => $row->loadMissing('unit.division')->unit->uid, 'division_uid' => $row->unit->division->uid],
            ExamScope::Unit => ['lesson_uid' => null, 'unit_uid' => $row->uid, 'division_uid' => $row->loadMissing('division')->division->uid],
            ExamScope::Division => ['lesson_uid' => null, 'unit_uid' => null, 'division_uid' => $row->uid],
        };
    }

    /**
     * Saves the quotas (auto) or the picked questions (manual). Everything must lie in the exam's scope.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncSelection(Exam $exam, array $data): void
    {
        $inScope = $this->outcomeUidsInScope($exam);

        if ($exam->selection_method === ExamSelection::AutoByOutcomes) {
            $exam->questions()->detach();

            if (! array_key_exists('quotas', $data)) {
                return;
            }

            $outside = array_diff(array_column($data['quotas'], 'unit_outcome_uid'), $inScope);

            if ($outside !== []) {
                throw ValidationException::withMessages(['quotas' => __('assessment.outcome_outside_scope')]);
            }

            $exam->quotas()->delete();

            foreach ($data['quotas'] as $quota) {
                $exam->quotas()->create(['unit_outcome_uid' => $quota['unit_outcome_uid'], 'question_count' => (int) $quota['question_count']]);
            }

            return;
        }

        $exam->quotas()->delete();

        if (! array_key_exists('question_ids', $data)) {
            return;
        }

        $questions = Question::query()->where('course_id', $exam->course_id)->whereKey($data['question_ids'])->get(['id', 'unit_outcome_uid', 'lesson_outcome_uid']);

        // A lesson exam may only use that lesson's own outcomes; wider exams go by unit outcome.
        $lessonOutcomes = $exam->scope === ExamScope::Lesson
            ? CourseContent::find($exam->course, Lesson::class, $exam->lesson_uid)?->outcomes()->pluck('uid')->all() ?? []
            : null;
        $outside = fn (Question $question): bool => $lessonOutcomes !== null
            ? ! in_array($question->lesson_outcome_uid, $lessonOutcomes, true)
            : ! in_array($question->unit_outcome_uid, $inScope, true);

        if ($questions->count() !== count($data['question_ids']) || $questions->contains($outside)) {
            throw ValidationException::withMessages(['question_ids' => __('assessment.question_outside_scope')]);
        }

        $exam->questions()->sync(collect($data['question_ids'])->values()->mapWithKeys(fn (int $id, int $i): array => [$id => ['sort_order' => $i + 1]])->all());
    }

    private function setStatus(Exam $exam, ContentStatus $status, string $action): Exam
    {
        return DB::transaction(function () use ($exam, $status, $action): Exam {
            $exam->update(['status' => $status]);
            Audit::record($action, AuditCategory::Content, $exam, $exam->title);

            return $exam;
        });
    }
}
