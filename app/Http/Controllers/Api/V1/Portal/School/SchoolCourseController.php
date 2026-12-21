<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\FieldDataKind;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\MediaAsset;
use App\Models\Unit;
use App\Services\Portal\SchoolContext;
use App\Support\BareqLessonPlayer;
use App\Support\ContentImage;
use App\Support\WidgetArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
                    'units' => $division->units->map(fn (Unit $unit): array => [
                        'uid' => $unit->uid,
                        'code' => $unit->code,
                        'title' => $unit->title,
                        'image_url' => ContentImage::url($unit->image_path),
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
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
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
