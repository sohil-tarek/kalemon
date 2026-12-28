<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerCanDoRating;
use App\Models\LearnerElementAttempt;
use App\Models\LearnerElementProgress;
use App\Models\LearnerElementStart;
use App\Models\LearnerUpload;
use App\Models\LessonOutcome;
use App\Models\TeacherGradingItem;
use App\Models\TeacherSubmission;
use Illuminate\Support\Facades\Storage;

/**
 * Lesson-player writes the companion spec owns: start, complete, submit, stories, Can-Do ratings, feedback.
 */
class StudentPlayer
{
    public function __construct(
        private StudentLessons $lessons,
        private StudentProgress $progress,
        private StudentCourses $courses,
        private LessonContent $content,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function start(Learner $learner, string $elementKey): array
    {
        $element = $this->lessons->element($learner, $elementKey);
        $course = $this->lessons->courseForLesson($element->lesson);

        LearnerElementStart::query()->firstOrCreate(
            [
                'learner_id' => $learner->id,
                'element_uid' => $element->uid,
            ],
            [
                'course_id' => $course->id,
                'lesson_uid' => $element->lesson->uid,
                'started_at' => now(),
            ],
        );

        $completed = LearnerElementProgress::query()
            ->where('learner_id', $learner->id)
            ->where('element_uid', $element->uid)
            ->exists();

        return [
            'element_uid' => $element->uid,
            'lesson_uid' => $element->lesson->uid,
            'started' => true,
            'completed' => $completed,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function complete(Learner $learner, string $elementKey, array $input = []): array
    {
        $element = $this->lessons->element($learner, $elementKey);
        $already = LearnerElementProgress::query()
            ->where('learner_id', $learner->id)
            ->where('element_uid', $element->uid)
            ->exists();

        $this->progress->complete($learner, $element->lesson->uid, $element->uid);

        $stars = 0;
        if (! $already) {
            $stars = 1;
            $learner->increment('stars');
        }

        $payload = $this->lessons->lessonPayload($element->lesson->fresh(), $learner);
        $elements = collect($payload['elements'])->where('locked', false);
        $required = $elements->filter(fn (array $row): bool => ($row['required'] ?? false) === true);
        $pool = $required->isEmpty() ? $elements : $required;
        $lessonComplete = $pool->every(fn (array $row): bool => ($row['completed'] ?? false) === true);
        $next = $elements->first(fn (array $row): bool => ($row['completed'] ?? false) === false);

        return [
            'element_uid' => $element->uid,
            'lesson_uid' => $element->lesson->uid,
            'stars_awarded' => $stars,
            'next_element_id' => $next['uid'] ?? null,
            'can_do_unlocked' => null,
            'lesson_complete' => $lessonComplete,
            'payload' => $input,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(Learner $learner, string $elementKey, array $input): array
    {
        $element = $this->lessons->element($learner, $elementKey);
        $course = $this->lessons->courseForLesson($element->lesson);
        $group = $learner->groups()->open()->where('learner_groups.course_id', $course->id)->first();
        abort_if($group === null, 404);

        $item = TeacherGradingItem::query()
            ->where('course_id', $course->id)
            ->where('published', true)
            ->where(function ($query) use ($element): void {
                $query->where('lesson_id', $element->lesson_id)->orWhereNull('lesson_id');
            })
            ->whereHas('groups', fn ($query) => $query->where('learner_groups.id', $group->id))
            ->orderByDesc('lesson_id')
            ->first();

        $upload = null;
        if (isset($input['upload_id'])) {
            $upload = LearnerUpload::query()
                ->where('learner_id', $learner->id)
                ->whereKey((int) $input['upload_id'])
                ->first();
            abort_if($upload === null, 404);
        }

        $audioUrl = $upload === null ? ($input['audio_url'] ?? null) : Storage::disk(config('kalemon.media.disk'))->url($upload->path);
        $type = $audioUrl !== null ? 'audio' : 'text';
        $body = $input['text'] ?? (isset($input['answers']) ? json_encode($input['answers']) : null);

        if ($item === null) {
            $attempt = LearnerElementAttempt::query()->create([
                'learner_id' => $learner->id,
                'course_id' => $course->id,
                'lesson_uid' => $element->lesson->uid,
                'element_uid' => $element->uid,
                'kind' => $type === 'audio' ? 'recording' : 'writing',
                'payload' => $input,
            ]);

            return [
                'id' => $attempt->id,
                'status' => 'pending',
                'element_uid' => $element->uid,
            ];
        }

        $attemptNo = TeacherSubmission::query()
            ->where('grading_item_id', $item->id)
            ->where('learner_id', $learner->id)
            ->count() + 1;

        if ($attemptNo > $item->max_attempts) {
            throw BusinessRuleException::make('SUBMISSION_ATTEMPTS_EXHAUSTED', 409, [], ['max' => $item->max_attempts]);
        }

        $submission = TeacherSubmission::query()->create([
            'institution_id' => $learner->institution_id,
            'grading_item_id' => $item->id,
            'learner_id' => $learner->id,
            'learner_group_id' => $group->id,
            'type' => $type,
            'attempt' => $attemptNo,
            'status' => 'pending',
            'body' => $body,
            'audio_url' => $audioUrl,
            'duration_sec' => $upload?->duration_sec,
            'submitted_at' => now(),
        ]);

        return [
            'id' => $submission->id,
            'status' => $submission->status,
            'element_uid' => $element->uid,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function story(Learner $learner, string $storyKey): array
    {
        $element = $this->lessons->element($learner, $storyKey);
        $payload = $this->content->element($element);
        $pages = $element->data['pages'] ?? $payload['data']['pages'] ?? [];

        return [
            'title' => $element->title,
            'lesson_uid' => $element->lesson->uid,
            'element_uid' => $element->uid,
            'pages' => is_array($pages) ? array_values($pages) : [],
            'gloss_lang' => $learner->gloss_lang ?? 'en',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rateCanDo(Learner $learner, string $canDoKey, string $rating): array
    {
        $outcome = $this->canDo($learner, $canDoKey);

        LearnerCanDoRating::query()->updateOrCreate(
            [
                'learner_id' => $learner->id,
                'lesson_outcome_uid' => $outcome->uid,
            ],
            ['rating' => $rating],
        );

        return [
            'id' => $outcome->uid,
            'statement' => $outcome->text,
            'rating' => $rating,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function feedback(Learner $learner, string $submissionId): array
    {
        $submission = TeacherSubmission::query()
            ->where('learner_id', $learner->id)
            ->whereKey((int) $submissionId)
            ->with(['item.criteria'])
            ->first();
        abort_if($submission === null, 404);

        $met = collect($submission->grade['criteria_met'] ?? [])->map(fn ($id): string => (string) $id);
        $grade = $submission->grade ?? [];
        $teacher = $submission->item === null
            ? null
            : InstitutionMember::query()->with('user')->find($submission->item->member_id);

        return [
            'item' => $submission->item?->title,
            'teacher_name' => $teacher?->user?->name,
            'graded_at' => $submission->graded_at?->toIso8601String(),
            'status' => $submission->status,
            'reopened' => $submission->status === 'reopened',
            'comment_text' => $grade['comment_text'] ?? null,
            'comment_audio_url' => $grade['comment_audio_url'] ?? null,
            'next_step' => $grade['next_step'] ?? null,
            'body' => $submission->body,
            'audio_url' => $submission->audio_url,
            'criteria' => $submission->item?->criteria->map(fn ($criterion): array => [
                'id' => (string) $criterion->id,
                'label' => $criterion->label,
                'met' => $met->contains((string) $criterion->id),
            ])->values()->all() ?? [],
            'annotations' => $grade['annotations'] ?? [],
        ];
    }

    public function canDo(Learner $learner, string $canDoKey): LessonOutcome
    {
        $outcome = LessonOutcome::query()
            ->where('status', '!=', ContentStatus::Archived)
            ->where(function ($query) use ($canDoKey): void {
                $query->where('uid', $canDoKey);
                if (ctype_digit($canDoKey)) {
                    $query->orWhere('id', (int) $canDoKey);
                }
            })
            ->first();
        abort_if($outcome === null, 404);

        $allowed = $this->courses->courses($learner)->contains(
            fn ($course): bool => $course->published_version_id === $outcome->course_version_id
        );
        abort_if(! $allowed, 404);

        return $outcome;
    }
}
