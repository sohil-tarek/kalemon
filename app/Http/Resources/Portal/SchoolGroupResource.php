<?php

namespace App\Http\Resources\Portal;

use App\Models\LearnerGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A class group of the school, as the "add student" form lists it.
 *
 * @mixin LearnerGroup
 */
class SchoolGroupResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'groups';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $teacher = $this->teachers->first();

        return [
            'name' => $this->name,
            'course_id' => $this->course_id,
            'course_name' => $this->course?->name,
            'learning_mode' => $this->teaching_mode->portalValue(),
            'teacher_name' => $teacher?->user?->name,
            'students_count' => (int) ($this->learners_count ?? 0),
        ];
    }
}
