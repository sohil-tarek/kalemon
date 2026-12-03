<?php

namespace App\Http\Resources;

use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Course
 */
class CourseResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'division_type' => $this->division_type->value,
            'division_type_label' => $this->division_type->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'visible_to_all_schools' => $this->visible_to_all_schools,
            'is_published' => $this->published_version_id !== null,
        ];
    }

    /**
     * When the course is listed for an institution, `meta.enablement` carries the switch state.
     *
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $pivot = $this->resource->getRelationValue('pivot');

        if ($pivot === null || ! isset($pivot->is_enabled)) {
            return [];
        }

        return ['enablement' => [
            'is_enabled' => (bool) $pivot->is_enabled,
            'enabled_at' => $pivot->enabled_at?->toIso8601ZuluString(),
            'disabled_at' => $pivot->disabled_at?->toIso8601ZuluString(),
        ]];
    }
}
