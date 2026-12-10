<?php

namespace App\Http\Resources\Portal;

use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A teacher as the school's teachers page shows it.
 *
 * @mixin InstitutionMember
 */
class TeacherResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'teachers';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $name = (string) $this->user?->name;

        return [
            'full_name' => $name,
            'email' => $this->user?->email,
            'gender' => $this->user?->gender,
            'avatar_initial' => mb_substr(trim(preg_replace('/^(أ\.|د\.|م\.)\s*/u', '', $name)), 0, 1),
            'courses' => $this->courses->map(fn (Course $course): array => ['id' => $course->id, 'name' => $course->name])->values()->all(),
            'is_supervisor' => $this->is_supervisor,
            'groups' => $this->groups->map(fn (LearnerGroup $group): array => ['id' => $group->id, 'name' => $group->name])->values()->all(),
            'groups_count' => (int) ($this->groups_count ?? $this->groups->count()),
            'pending_grading_count' => $this->pending_grading_count,
            'last_login_at' => $this->user?->last_active_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'source' => $this->source->value,
            'is_new' => $this->created_at !== null && $this->created_at->gte(now()->subDays(7)),
            'status' => $this->status === UserStatus::Suspended ? 'disabled' : 'active',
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
        $disabled = $this->status === UserStatus::Suspended;
        $hasGroups = (int) ($this->groups_count ?? $this->groups->count()) > 0;

        return ['can' => [
            'update' => $permissions->allows($member, SchoolPermissions::TEACHERS_UPDATE),
            'disable' => ! $disabled && ! $hasGroups && $permissions->allows($member, SchoolPermissions::TEACHERS_DISABLE),
            'enable' => $disabled && $permissions->allows($member, SchoolPermissions::TEACHERS_DISABLE),
            'delete' => ! $hasGroups && $this->user?->last_active_at === null && $permissions->allows($member, SchoolPermissions::TEACHERS_DELETE),
        ]];
    }
}
