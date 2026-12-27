<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\Division;
use App\Models\Exam;
use App\Support\ContentImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A level / grade / stage of one course version. Includable: units, units.lessons, vocabularyItems.
 *
 * @mixin Division
 */
class DivisionResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'units' => UnitResource::class,
        'vocabularyItems' => VocabularyItemResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'code' => $this->code,
            'name' => $this->name,
            'sort_order' => $this->sort_order,
            'is_visible_to_students' => $this->is_visible_to_students,
            'image_url' => ContentImage::url($this->image_path),
            'units_count' => fn (): int => $this->units_count ?? $this->units()->count(),
            'exam' => fn (): ?array => ExamResource::summary(
                Preloaded::get($this->resource, 'exam', fn (): ?Exam => $this->resource->relationLoaded('exam') ? $this->resource->exam : $this->resource->exam()->first()),
            ),
        ];
    }
}
