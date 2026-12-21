<?php

namespace App\Http\Resources\Portal;

use App\Models\LearnerGroup;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A class group as the groups page (and the add-student form) shows it.
 *
 * @mixin LearnerGroup
 */
class GroupResource extends JsonApiResource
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
        $lead = $this->resource->leadTeacher();
        $assistant = $this->resource->assistantTeacher();

        return [
            'name' => $this->name,
            'promo_code' => $this->promo_code,
            'course' => ['id' => $this->course_id, 'code' => $this->course?->code, 'name' => $this->course?->name],
            'course_id' => $this->course_id,
            'course_name' => $this->course?->name,
            'learning_mode' => $this->teaching_mode->portalValue(),
            'grade_level' => $this->grade_level,
            'grade_levels' => $this->resource->gradeLevels(),
            'divisions' => $this->resource->divisionCards(),
            'lead_teacher' => $lead === null ? null : ['id' => $lead->id, 'name' => $lead->user?->name],
            'assistant_teacher' => $assistant === null ? null : ['id' => $assistant->id, 'name' => $assistant->user?->name],
            'teacher_name' => $lead?->user?->name,
            'students_count' => (int) ($this->learners_count ?? $this->learners()->count()),
            'duration_type' => $this->duration_type->value,
            'expires_at' => $this->expires_at?->toDateString(),
            'status' => $this->resource->status(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        if (! app()->bound(SchoolContext::class)) {
            return [];
        }

        $member = app(SchoolContext::class)->member;
        $permissions = app(SchoolPermissions::class);
        $archived = $this->archived_at !== null;

        return ['can' => [
            'update' => ! $archived && $permissions->allows($member, SchoolPermissions::GROUPS_UPDATE),
            'archive' => ! $archived && $permissions->allows($member, SchoolPermissions::GROUPS_ARCHIVE),
            'unarchive' => $archived && $permissions->allows($member, SchoolPermissions::GROUPS_ARCHIVE),
            'delete' => $permissions->allows($member, SchoolPermissions::GROUPS_DELETE),
        ]];
    }
}
