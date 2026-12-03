<?php

namespace App\Http\Resources;

use App\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Enrollment
 */
class EnrollmentResource extends JsonApiResource
{
    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'course' => CourseResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'course_id' => $this->course_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'progress_percent' => (float) $this->progress_percent,
            'current_division_uid' => $this->current_division_uid,
            'current_unit_uid' => $this->current_unit_uid,
            'archived_at' => $this->archived_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
