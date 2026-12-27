<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\Exam;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Support\ContentImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * Includable: outcomes, lessons, lessons.elements.
 *
 * @mixin Unit
 */
class UnitResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'outcomes' => UnitOutcomeResource::class,
        'lessons' => LessonResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'division_uid' => fn (): string => Preloaded::get($this->resource, 'division_uid', fn () => $this->resource->loadMissing('division')->division->uid),
            'code' => $this->code,
            'title' => $this->title,
            'dominant_axis_id' => $this->dominant_axis_id,
            'sort_order' => $this->sort_order,
            'image_url' => ContentImage::url($this->image_path),
            'lessons_count' => fn (): int => $this->lessons_count ?? $this->lessons()->count(),
            'outcomes_count' => fn (): int => $this->outcomes_count ?? $this->outcomes()->count(),
            'gaps_count' => fn (): int => Preloaded::get($this->resource, 'gaps_count', fn () => UnitOutcome::query()->where('unit_id', $this->id)->gaps()->count()),
            'exam' => fn (): ?array => ExamResource::summary(
                Preloaded::get($this->resource, 'exam', fn (): ?Exam => $this->resource->relationLoaded('exam') ? $this->resource->exam : $this->resource->exam()->first()),
            ),
        ];
    }
}
