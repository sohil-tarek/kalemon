<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\Lesson;
use App\Support\ContentImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * Includable: outcomes, elements.
 *
 * @mixin Lesson
 */
class LessonResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'outcomes' => LessonOutcomeResource::class,
        'elements' => LessonElementResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'unit_uid' => fn (): string => Preloaded::get($this->resource, 'unit_uid', fn () => $this->resource->loadMissing('unit')->unit->uid),
            'code' => $this->code,
            'title' => $this->title,
            'function' => $this->function->value,
            'function_label' => $this->function->label(),
            'sort_order' => $this->sort_order,
            'image_url' => ContentImage::url($this->image_path),
            'elements_count' => fn (): int => $this->elements_count ?? $this->elements()->count(),
            'outcomes_count' => fn (): int => $this->outcomes_count ?? $this->outcomes()->count(),
        ];
    }
}
