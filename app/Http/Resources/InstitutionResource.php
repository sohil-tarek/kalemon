<?php

namespace App\Http\Resources;

use App\Models\Institution;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Institution
 */
class InstitutionResource extends JsonApiResource
{
    /**
     * Includable with ?include=country,courses,admins,admins.user
     *
     * @var array<string, class-string>
     */
    public $relationships = [
        'country' => CountryResource::class,
        'courses' => CourseResource::class,
        'admins' => InstitutionMemberResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'country_code' => $this->country_code,
            'timezone' => $this->timezone,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'trial_ends_at' => $this->trial_ends_at?->toDateString(),
            'student_seats' => $this->student_seats,
            'teacher_seats' => $this->teacher_seats,
            'staff_seats' => $this->staff_seats,
            'used_student_seats' => fn (): int => $this->used_student_seats_count ?? $this->usedStudentSeats(),
            'used_teacher_seats' => fn (): int => $this->used_teacher_seats_count ?? $this->usedTeacherSeats(),
            'used_staff_seats' => fn (): int => $this->used_staff_seats_count ?? $this->usedStaffSeats(),
            'groups_count' => fn (): int => $this->groups_count ?? $this->groups()->count(),
            'enabled_courses_count' => fn (): int => $this->enabled_courses_count ?? $this->courses()->wherePivot('is_enabled', true)->count(),
            'contract_start' => $this->contract_start?->toDateString(),
            'contract_end' => $this->contract_end?->toDateString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $viewer = $request->user();

        if ($viewer === null) {
            return [];
        }

        return ['can' => [
            'update' => $viewer->can('update', $this->resource),
            'suspend' => $viewer->can('suspend', $this->resource),
            'activate' => $viewer->can('activate', $this->resource),
            'manage_courses' => $viewer->can('manageCourses', $this->resource),
        ]];
    }
}
