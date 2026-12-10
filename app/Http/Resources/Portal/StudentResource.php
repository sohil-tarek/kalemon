<?php

namespace App\Http\Resources\Portal;

use App\Enums\GuardianLinkStatus;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Models\InstitutionGuardian;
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
            'gender' => $this->user?->gender,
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
            'parents' => $this->parents(),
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
     * The guardian to show in the table: the best-placed one (linked, then pending_email, then
     * invited, then disabled). All of them are in `parents`.
     *
     * @return array{status: string, name: string|null, contact: string|null}
     */
    private function parent(): array
    {
        $parents = $this->parents();

        if ($parents === []) {
            return ['status' => 'none', 'name' => null, 'contact' => null];
        }

        $rank = ['linked' => 0, 'pending_email' => 1, 'invited' => 2, 'disabled' => 3];
        usort($parents, fn (array $a, array $b): int => $rank[$a['status']] <=> $rank[$b['status']]);

        return $parents[0];
    }

    /**
     * Every guardian of the student: linked, pending_email (account made, email not confirmed),
     * invited (invitation not accepted, or a phone number), disabled (turned off by this school).
     *
     * @return list<array{status: string, name: string|null, contact: string|null}>
     */
    private function parents(): array
    {
        $parents = $this->guardianLinks->map(function (LearnerGuardian $link): array {
            $guardian = $link->guardian;
            $row = $guardian?->guardianSchools->firstWhere('institution_id', $this->institution_id);

            $status = match (true) {
                $guardian === null, $link->status === GuardianLinkStatus::Invited, $guardian->status === UserStatus::Invited => 'invited',
                $row?->status === InstitutionGuardian::DISABLED, $guardian->status === UserStatus::Suspended => 'disabled',
                $row !== null && $guardian->email_verified_at === null => 'pending_email',
                default => 'linked',
            };

            return ['status' => $status, 'name' => $guardian?->name, 'contact' => $link->contact];
        })->values()->all();

        if ($this->guardian_id !== null && ! $this->guardianLinks->contains('guardian_id', $this->guardian_id)) {
            $parents[] = ['status' => 'linked', 'name' => $this->guardian?->name, 'contact' => null];
        }

        return $parents;
    }
}
