<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\FieldDataKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExamResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\Unit;
use App\Services\Portal\SchoolContext;
use App\Support\BareqLessonPlayer;
use App\Support\ContentImage;
use App\Support\WidgetArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Published course content a school can read: divisions, units, lessons and lesson elements.
 */
class SchoolCourseController extends Controller
{
    /**
     * One switched-on course, with the published divisions, units and lessons.
     */
    public function show(Request $request, Course $course): JsonResponse
    {
        $this->assertEnabled($request, $course);

        $divisions = $course->published_version_id === null
            ? collect()
            : Division::query()
                ->where('course_version_id', $course->published_version_id)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->with([
                    'units' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                ])
                ->get();

        $exams = Exam::query()
            ->where('course_id', $course->id)
            ->where('status', ContentStatus::Published)
            ->whereIn('scope', [ExamScope::Division, ExamScope::Unit])
            ->orderBy('id')
            ->get();
        $divisionExams = $exams->where('scope', ExamScope::Division)->keyBy('division_uid');
        $unitExams = $exams->where('scope', ExamScope::Unit)->keyBy('unit_uid');

        return new JsonResponse(['data' => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => [
                'name' => $course->name,
                'code' => $course->code,
                'divisions' => $divisions->map(fn (Division $division): array => [
                    'uid' => $division->uid,
                    'code' => $division->code,
                    'name' => $division->name,
                    'image_url' => ContentImage::url($division->image_path),
                    'exam' => ExamResource::summary($divisionExams->get($division->uid)),
                    'units' => $division->units->map(fn (Unit $unit): array => [
                        'uid' => $unit->uid,
                        'code' => $unit->code,
                        'title' => $unit->title,
                        'image_url' => ContentImage::url($unit->image_path),
                        'exam' => ExamResource::summary($unitExams->get($unit->uid)),
                        'lessons' => $unit->lessons->map(fn (Lesson $lesson): array => [
                            'uid' => $lesson->uid,
                            'code' => $lesson->code,
                            'title' => $lesson->title,
                            'image_url' => ContentImage::url($lesson->image_path),
                        ])->values()->all(),
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * One published lesson of a switched-on course, with its content elements.
     */
    public function lesson(Request $request, Course $course, Lesson $lesson): JsonResponse
    {
        $this->assertEnabled($request, $course);

        if ($course->published_version_id === null
            || $lesson->course_version_id !== $course->published_version_id
            || $lesson->status === ContentStatus::Archived) {
            abort(404);
        }

        $lesson->load([
            'unit:id,uid',
            'elements' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
        ]);

        return new JsonResponse(['data' => [
            'type' => 'lessons',
            'id' => $lesson->uid,
            'attributes' => [
                'code' => $lesson->code,
                'title' => $lesson->title,
                'image_url' => ContentImage::url($lesson->image_path),
                'unit_uid' => $lesson->unit->uid,
                'elements' => $lesson->elements->map(fn (LessonElement $element): array => [
                    'uid' => $element->uid,
                    'title' => $element->title,
                    'content_type_id' => $element->content_type_id,
                    'phase' => $element->phase->value,
                    'sort_order' => $element->sort_order,
                    'image_url' => ContentImage::url($element->image_path),
                    'data' => BareqLessonPlayer::withPublicUrl($element->data ?? []),
                ])->values()->all(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * One published element of a course switched on for the school.
     * `{element}` is the element uid, or its numeric id.
     */
    public function element(Request $request, string $elementUid): JsonResponse
    {
        $school = app(SchoolContext::class)->schoolFor($request);
        $versionIds = $school->courses()
            ->wherePivot('is_enabled', true)
            ->whereNotNull('courses.published_version_id')
            ->pluck('courses.published_version_id');

        $element = LessonElement::query()
            ->whereIn('course_version_id', $versionIds)
            ->where('status', '!=', ContentStatus::Archived)
            ->where(function ($query) use ($elementUid): void {
                $query->where('uid', $elementUid);

                if (ctype_digit($elementUid)) {
                    $query->orWhere('id', (int) $elementUid);
                }
            })
            ->with(['contentType.fields', 'lesson:id,uid,status'])
            ->first();

        if ($element === null || $element->lesson === null || $element->lesson->status === ContentStatus::Archived) {
            abort(404);
        }

        $widget = WidgetArchive::forElement($element);

        return new JsonResponse(['data' => [
            'type' => 'lesson_elements',
            'id' => $element->uid,
            'attributes' => [
                'title' => $element->title,
                'image_url' => ContentImage::url($element->image_path),
                'data' => BareqLessonPlayer::withPublicUrl($element->data ?? []),
                'files' => $this->files($element),
                'widget_url' => WidgetArchive::url($widget?->path),
                'type' => [
                    'id' => $element->contentType->id,
                    'name' => $element->contentType->name,
                    'symbol' => $element->contentType->symbol,
                    'image_url' => ContentImage::url($element->contentType->image_path),
                ],
                'phase' => $element->phase->value,
                'sort_order' => $element->sort_order,
                'lesson_uid' => $element->lesson->uid,
                'exam' => $this->exam($element),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * One published exam of a course switched on for the school, with its settings, quotas and questions.
     */
    public function examShow(Request $request, int $examId): JsonResponse
    {
        $school = app(SchoolContext::class)->schoolFor($request);
        $courseIds = $school->courses()
            ->wherePivot('is_enabled', true)
            ->pluck('courses.id');

        $found = Exam::query()
            ->whereKey($examId)
            ->whereIn('course_id', $courseIds)
            ->where('status', ContentStatus::Published)
            ->with(['quotas', 'questions.options'])
            ->first();

        abort_if($found === null, 404);

        return new JsonResponse(['data' => [
            'type' => 'exams',
            'id' => (string) $found->id,
            'attributes' => $this->examPayload($found),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Exam settings and questions when this element is an exam. Null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private function exam(LessonElement $element): ?array
    {
        $examId = $element->exam_id ?? $this->examIdFromData($element);

        if ($examId === null) {
            return null;
        }

        $courseId = CourseVersion::query()->whereKey($element->course_version_id)->value('course_id');
        $exam = Exam::query()
            ->whereKey($examId)
            ->where('course_id', $courseId)
            ->with(['quotas', 'questions.options'])
            ->first();

        return $exam === null ? null : $this->examPayload($exam);
    }

    /**
     * @return array<string, mixed>
     */
    private function examPayload(Exam $exam): array
    {
        return [
            'id' => $exam->id,
            'title' => $exam->title,
            'scope' => $exam->scope->value,
            'division_uid' => $exam->division_uid,
            'unit_uid' => $exam->unit_uid,
            'lesson_uid' => $exam->lesson_uid,
            'selection_method' => $exam->selection_method->value,
            'pass_threshold' => $exam->pass_threshold,
            'max_attempts' => $exam->max_attempts,
            'time_limit_minutes' => $exam->time_limit_minutes,
            'shuffle_questions' => $exam->shuffle_questions,
            'counts_toward_mastery' => $exam->counts_toward_mastery,
            'status' => $exam->status->value,
            'quotas' => $exam->quotas->map(fn ($quota): array => [
                'unit_outcome_uid' => $quota->unit_outcome_uid,
                'question_count' => $quota->question_count,
            ])->values()->all(),
            'questions' => $this->examQuestions($exam)->map(fn (Question $question): array => $this->question($question))->values()->all(),
        ];
    }

    private function examIdFromData(LessonElement $element): ?int
    {
        foreach ($element->contentType->fields as $field) {
            if ($field->data_kind !== FieldDataKind::Exam) {
                continue;
            }

            $value = $element->data[$field->field_key] ?? null;

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * Manual exams keep their picked questions. Auto exams draw from the published bank of their outcomes.
     *
     * @return Collection<int, Question>
     */
    private function examQuestions(Exam $exam): Collection
    {
        if ($exam->selection_method === ExamSelection::Manual) {
            return $exam->questions
                ->filter(fn (Question $question): bool => $question->status === ContentStatus::Published)
                ->values();
        }

        return Question::query()
            ->where('course_id', $exam->course_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('unit_outcome_uid', $exam->quotas->pluck('unit_outcome_uid'))
            ->with('options')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function question(Question $question): array
    {
        return [
            'id' => $question->id,
            'type' => $question->type->value,
            'prompt' => $question->prompt,
            'prompt_image_url' => $this->mediaFile($question->prompt_image_media_id)['url'] ?? null,
            'prompt_audio_url' => $this->mediaFile($question->prompt_audio_media_id)['url'] ?? null,
            'explanation' => $question->explanation,
            'explanation_image_url' => $this->mediaFile($question->explanation_image_media_id)['url'] ?? null,
            'lesson_outcome_uid' => $question->lesson_outcome_uid,
            'unit_outcome_uid' => $question->unit_outcome_uid,
            'options' => $question->options->map(fn ($option): array => [
                'id' => $option->id,
                'text' => $option->text,
                'image_url' => $this->mediaFile($option->media_id)['url'] ?? null,
                'is_correct' => $option->is_correct,
                'correct_position' => $option->correct_position,
                'match_key' => $option->match_key,
                'side' => $option->side?->value,
                'sort_order' => $option->sort_order,
            ])->values()->all(),
        ];
    }

    /**
     * Public URLs of the media files stored in the element content.
     *
     * @return array<string, mixed>
     */
    private function files(LessonElement $element): array
    {
        $data = $element->data ?? [];
        $files = [];

        foreach ($element->contentType->fields as $field) {
            $value = $data[$field->field_key] ?? null;

            if (in_array($field->data_kind, [FieldDataKind::Image, FieldDataKind::VideoFile, FieldDataKind::AudioFile, FieldDataKind::ArchiveFile, FieldDataKind::TranscriptFile], true)) {
                $files[$field->field_key] = $this->mediaFile($value);
            }

            if ($field->data_kind === FieldDataKind::ImageText && is_array($value)) {
                $files[$field->field_key] = collect($value)->map(fn (mixed $item): ?array => $this->mediaFile(is_array($item) ? ($item['image'] ?? null) : null))->all();
            }
        }

        return $files;
    }

    /**
     * @return array{id: int, url: string|null, kind: string}|null
     */
    private function mediaFile(mixed $value): ?array
    {
        if (! is_numeric($value)) {
            return null;
        }

        $media = MediaAsset::query()->find((int) $value);

        if ($media === null) {
            return null;
        }

        return [
            'id' => $media->id,
            'kind' => $media->kind->value,
            'url' => $media->external_url ?? ($media->path !== null ? Storage::disk($media->disk)->url($media->path) : null),
        ];
    }

    private function assertEnabled(Request $request, Course $course): void
    {
        $school = app(SchoolContext::class)->schoolFor($request);

        $enabled = $school->courses()
            ->wherePivot('is_enabled', true)
            ->whereKey($course->id)
            ->exists();

        abort_unless($enabled, 404);
    }
}
