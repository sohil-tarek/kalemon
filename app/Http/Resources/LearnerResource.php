<?php

namespace App\Http\Resources;

use App\Models\Learner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin Learner
 */
class LearnerResource extends JsonApiResource
{
    /**
     * Includable with ?include=guardian,user,country,enrollments,enrollments.course
     *
     * @var array<string, class-string>
     */
    public $relationships = [
        'guardian' => UserResource::class,
        'user' => UserResource::class,
        'country' => CountryResource::class,
        'enrollments' => EnrollmentResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'birth_year' => $this->birth_year,
            'age' => $this->birth_year === null ? null : (int) now()->format('Y') - $this->birth_year,
            'is_adult' => $this->is_adult,
            'country_code' => $this->country_code,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'email' => fn (): ?string => $this->user?->email,
            'guardian_email' => fn (): ?string => $this->guardian?->email,
            'active_enrollments_count' => fn (): int => $this->active_enrollments_count ?? $this->enrollments()->where('status', 'active')->count(),
            'last_active_at' => $this->last_active_at?->toIso8601ZuluString(),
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
            'resend_invitation' => $viewer->can('resendInvitation', $this->resource),
            'manage_enrollments' => $viewer->can('manageEnrollments', $this->resource),
            'export' => $viewer->can('export', $this->resource),
        ]];
    }
}
