<?php

namespace App\Http\Resources;

use App\Models\Division;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A level / grade / stage of one course version. Its JSON:API id is the stable `uid`.
 *
 * @mixin Division
 */
class DivisionResource extends JsonApiResource
{
    public function toId(Request $request): string
    {
        return $this->uid;
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'course_version_id' => $this->course_version_id,
            'code' => $this->code,
            'name' => $this->name,
            'sort_order' => $this->sort_order,
            'is_visible_to_students' => $this->is_visible_to_students,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'units_count' => fn (): int => $this->units_count ?? $this->units()->count(),
        ];
    }
}
