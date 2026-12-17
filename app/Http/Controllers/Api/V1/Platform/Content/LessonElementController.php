<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Enums\FieldDataKind;
use App\Http\Requests\Platform\Content\LessonElementRequest;
use App\Http\Resources\LessonElementResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\VocabularyItem;
use App\Support\ContentImage;
use App\Support\WidgetArchive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lesson elements (عناصر الدرس). Filter by lesson: filter[lesson]=<uid>.
 * Includes: contentType, lessonOutcome, vocabularyItems.
 */
class LessonElementController extends ContentController
{
    protected function model(): string
    {
        return LessonElement::class;
    }

    protected function resource(): string
    {
        return LessonElementResource::class;
    }

    protected function parameter(): string
    {
        return 'element';
    }

    protected function parent(): ?array
    {
        return ['lesson', 'lessons', 'lesson_id'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with(['lesson:id,uid', 'lessonOutcome:id,uid', 'vocabularyItems:id,uid']);
    }

    protected function includes(): array
    {
        return ['lesson', 'contentType', 'lessonOutcome', 'vocabularyItems'];
    }

    #[Authorize('update', 'course')]
    public function store(LessonElementRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $lesson = Lesson::query()->inVersion($version)->where('uid', $request->input('lesson_uid'))->firstOrFail();

        $element = DB::transaction(function () use ($request, $version, $lesson): LessonElement {
            $element = $this->editor->create($version, LessonElement::class, [
                'lesson_id' => $lesson->id,
                'content_type_id' => $request->integer('content_type_id'),
                'lesson_outcome_id' => $this->outcomeId($lesson, $request->input('lesson_outcome_uid')),
                'title' => $request->input('title'),
                'phase' => $request->input('phase'),
                'sort_order' => (int) $lesson->elements()->max('sort_order') + 1,
                'data' => $request->input('data', []),
                'exam_id' => $request->input('exam_id'),
                ...$this->uploadedImage($request),
            ]);

            $this->syncVocabulary($element, $lesson, $request->input('vocabulary_item_uids', []));
            WidgetArchive::sync($element);
            $this->mirrorExam($element);

            return $element->refresh();
        });

        return $this->created($element);
    }

    #[Authorize('update', 'course')]
    public function update(LessonElementRequest $request, Course $course, CourseVersion $version, LessonElement $element): LessonElementResource
    {
        $element = DB::transaction(function () use ($request, $element): LessonElement {
            $previous = $element->image_path;
            $changes = [
                ...$request->safe()->only(['title', 'phase', 'exam_id']),
                ...$this->uploadedImage($request),
            ];

            if ($request->has('lesson_outcome_uid')) {
                $changes['lesson_outcome_id'] = $this->outcomeId($element->lesson, $request->input('lesson_outcome_uid'));
            }

            if ($request->has('data')) {
                $changes['data'] = [...($element->data ?? []), ...$request->input('data', [])];
            }

            $element = $this->editor->update($element, $changes);

            if ($request->has('vocabulary_item_uids')) {
                $this->syncVocabulary($element, $element->lesson, $request->input('vocabulary_item_uids', []));
            }

            ContentImage::forget($previous === $element->image_path ? null : $previous);
            WidgetArchive::sync($element);
            $this->mirrorExam($element);

            return $element->refresh();
        });

        return new LessonElementResource($element->load('vocabularyItems'));
    }

    /**
     * An exam field inside data is also stored on the element, so the exam list and
     * exam-in-use checks keep seeing it as exam_id.
     */
    private function mirrorExam(LessonElement $element): void
    {
        $element->loadMissing('contentType.fields');
        $fields = $element->contentType->fields->where('data_kind', FieldDataKind::Exam);

        if ($fields->isEmpty()) {
            return;
        }

        $value = null;

        foreach ($fields as $field) {
            $raw = $element->data[$field->field_key] ?? null;

            if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
                $value = (int) $raw;
                break;
            }
        }

        if ($element->exam_id !== $value) {
            $element->update(['exam_id' => $value]);
        }
    }

    private function outcomeId(Lesson $lesson, ?string $uid): ?int
    {
        if ($uid === null) {
            return null;
        }

        return $lesson->outcomes()->where('uid', $uid)->value('id')
            ?? throw ValidationException::withMessages(['lesson_outcome_uid' => __('validation.custom.lesson_outcome_uid.same_lesson')]);
    }

    /**
     * Vocabulary must come from the level list of the lesson's division (rule 7).
     *
     * @param  list<string>  $uids
     */
    private function syncVocabulary(LessonElement $element, Lesson $lesson, array $uids): void
    {
        $items = VocabularyItem::query()
            ->where('division_id', $lesson->unit->division_id)
            ->whereIn('uid', $uids)
            ->pluck('id', 'uid');

        if ($items->count() !== count($uids)) {
            throw ValidationException::withMessages(['vocabulary_item_uids' => __('validation.custom.vocabulary_item_uids.same_division')]);
        }

        $element->vocabularyItems()->sync(
            collect($uids)->values()->mapWithKeys(fn (string $uid, int $i): array => [$items[$uid] => ['sort_order' => $i + 1]])->all()
        );
    }
}
