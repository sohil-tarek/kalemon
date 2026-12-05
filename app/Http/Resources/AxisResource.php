<?php

namespace App\Http\Resources;

use App\Models\Axis;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Axis
 */
class AxisResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'axes';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'course_id' => $this->course_id,
            'code' => $this->code,
            'name' => $this->name,
            'color' => $this->color,
            'sort_order' => $this->sort_order,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'unit_outcomes_count' => fn (): int => $this->unit_outcomes_count ?? $this->unitOutcomes()->count(),
        ];
    }
}
