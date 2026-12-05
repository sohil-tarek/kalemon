<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\UnitOutcome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin UnitOutcome
 */
class UnitOutcomeResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'axis' => AxisResource::class,
        'lessonOutcomes' => LessonOutcomeResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'unit_uid' => fn (): string => Preloaded::get($this->resource, 'unit_uid', fn () => $this->resource->loadMissing('unit')->unit->uid),
            'axis_id' => $this->axis_id,
            'code' => $this->code,
            'text' => $this->text,
            'fed_by_count' => fn (): int => $this->lesson_outcomes_count ?? $this->lessonOutcomes()->count(),
            'is_gap' => fn (): bool => ($this->lesson_outcomes_count ?? $this->lessonOutcomes()->count()) === 0,
        ];
    }
}
