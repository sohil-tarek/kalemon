<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\LessonElement;
use App\Support\BareqLessonPlayer;
use App\Support\ContentImage;
use App\Support\WidgetArchive;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * Includable: contentType, lessonOutcome, vocabularyItems.
 *
 * @mixin LessonElement
 */
class LessonElementResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'lesson' => LessonResource::class,
        'contentType' => ContentTypeResource::class,
        'lessonOutcome' => LessonOutcomeResource::class,
        'vocabularyItems' => VocabularyItemResource::class,
    ];

    public function toType(Request $request): string
    {
        return 'lesson_elements';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $widget = WidgetArchive::forElement($this->resource);

        return [
            ...$this->versionAttributes(),
            'lesson_uid' => fn (): string => Preloaded::get($this->resource, 'lesson_uid', fn () => $this->resource->loadMissing('lesson')->lesson->uid),
            'content_type_id' => $this->content_type_id,
            'lesson_outcome_uid' => fn (): ?string => Preloaded::get($this->resource, 'lesson_outcome_uid', fn () => $this->resource->loadMissing('lessonOutcome')->lessonOutcome?->uid),
            'title' => $this->title,
            'phase' => $this->phase->value,
            'phase_label' => $this->phase->label(),
            'sort_order' => $this->sort_order,
            'image_url' => ContentImage::url($this->image_path),
            'widget_name' => $widget?->name,
            'widget_path' => $widget?->path,
            'widget_url' => WidgetArchive::url($widget?->path),
            'data' => (object) BareqLessonPlayer::withPublicUrl($this->data ?? []),
            'exam_id' => $this->exam_id,
            'vocabulary_item_uids' => fn (): array => Preloaded::get($this->resource, 'vocabulary_item_uids', fn () => $this->resource->loadMissing('vocabularyItems')->vocabularyItems->pluck('uid')->all()),
        ];
    }
}
