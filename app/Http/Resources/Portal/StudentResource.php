<?php

namespace App\Http\Resources\Portal;

use App\Enums\GuardianLinkStatus;
use App\Enums\LearnerStatus;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\LearnerGuardian;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\SchoolPermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A student as the school's students page shows it (table and cards).
 *
 * @mixin Learner
 */
class StudentResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'students';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $age = $this->birth_year === null ? null : (int) now()->format('Y') - $this->birth_year;

        return [
            'full_name' => $this->name,
            'email' => $this->user?->email,
            'avatar_initial' => mb_substr(trim($this->name), 0, 1),
            'age' => $age,
            'is_minor' => $age === null ? ! $this->is_adult : $age < 18,
            'enrollments' => $this->groups->map(fn (LearnerGroup $group): array => [
                'group_id' => $group->id,
                'group_name' => $group->name,
                'course_id' => $group->course_id,
                'course_name' => $group->course?->name,
                'learning_mode' => $group->teaching_mode->portalValue(),
            ])->values()->all(),
            'parent' => $this->parent(),
            'last_login_at' => $this->user?->last_active_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'source' => $this->source->value,
            'is_new' => $this->created_at !== null && $this->created_at->gte(now()->subDays(7)),
            'status' => $this->status === LearnerStatus::Suspended ? 'disabled' : 'active',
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
        $disabled = $this->status === LearnerStatus::Suspended;

        return ['can' => [
            'update' => $permissions->allows($member, SchoolPermissions::STUDENTS_UPDATE),
            'disable' => ! $disabled && $permissions->allows($member, SchoolPermissions::STUDENTS_DISABLE),
            'enable' => $disabled && $permissions->allows($member, SchoolPermissions::STUDENTS_DISABLE),
            'delete' => $this->user?->last_active_at === null && $permissions->allows($member, SchoolPermissions::STUDENTS_DELETE),
        ]];
    }

    /**
     * @return array{status: string, name: string|null, contact: string|null}
     */
    private function parent(): array
    {
        /** @var LearnerGuardian|null $linked */
        $linked = $this->guardianLinks->first(fn (LearnerGuardian $link): bool => $link->status === GuardianLinkStatus::Linked);

        if ($linked !== null) {
            return ['status' => 'linked', 'name' => $linked->guardian?->name, 'contact' => $linked->contact];
        }

        if ($this->guardian_id !== null) {
            return ['status' => 'linked', 'name' => $this->guardian?->name, 'contact' => null];
        }

        $invited = $this->guardianLinks->first();

        return $invited === null
            ? ['status' => 'none', 'name' => null, 'contact' => null]
            : ['status' => 'invited', 'name' => $invited->guardian?->name, 'contact' => $invited->contact];
    }
}
