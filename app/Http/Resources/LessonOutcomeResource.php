<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\LessonOutcome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin LessonOutcome
 */
class LessonOutcomeResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'unitOutcome' => UnitOutcomeResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'lesson_uid' => fn (): string => Preloaded::get($this->resource, 'lesson_uid', fn () => $this->resource->loadMissing('lesson')->lesson->uid),
            'unit_outcome_uid' => fn (): string => Preloaded::get($this->resource, 'unit_outcome_uid', fn () => $this->resource->loadMissing('unitOutcome')->unitOutcome->uid),
            'axis_id' => fn (): int => Preloaded::get($this->resource, 'axis_id', fn () => $this->resource->loadMissing('unitOutcome')->unitOutcome->axis_id),
            'number' => $this->number,
            'text' => $this->text,
            'elements_count' => fn (): int => $this->elements_count ?? $this->elements()->count(),
        ];
    }
}
