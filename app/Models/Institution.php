<?php

namespace App\Models;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use Database\Factories\InstitutionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school that buys seats and switches courses on or off.
 */
#[Fillable(['name', 'name_en', 'logo_disk', 'logo_path', 'logo_file_name', 'logo_size_bytes', 'settings_version', 'country_code', 'timezone', 'status', 'trial_ends_at', 'student_seats', 'teacher_seats', 'staff_seats', 'report_growth_threshold', 'report_weekly_days_target', 'badge_upload_policy', 'certificate_issue_policy', 'certificate_types', 'certificate_template', 'level_mastery_threshold', 'academic_terms', 'holidays', 'weekend_days', 'contract_start', 'contract_end', 'created_by'])]
class Institution extends Model
{
    /**
     * Learner statuses that occupy a student seat.
     */
    public const SEAT_LEARNER_STATUSES = [LearnerStatus::Active, LearnerStatus::PendingInvite];

    /**
     * Membership statuses that occupy a teacher seat.
     */
    public const SEAT_MEMBER_STATUSES = [UserStatus::Active, UserStatus::Invited];

    /** @use HasFactory<InstitutionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InstitutionStatus::class,
            'trial_ends_at' => 'date',
            'contract_start' => 'date',
            'contract_end' => 'date',
            'student_seats' => 'integer',
            'logo_size_bytes' => 'integer',
            'settings_version' => 'integer',
            'teacher_seats' => 'integer',
            'staff_seats' => 'integer',
            'report_growth_threshold' => 'float',
            'certificate_types' => 'array',
            'certificate_template' => 'array',
            'level_mastery_threshold' => 'float',
            'academic_terms' => 'array',
            'holidays' => 'array',
            'weekend_days' => 'array',
            'report_weekly_days_target' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<InstitutionMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(InstitutionMember::class);
    }

    /**
     * @return HasMany<Learner, $this>
     */
    public function learners(): HasMany
    {
        return $this->hasMany(Learner::class);
    }

    /**
     * School admins of this institution.
     *
     * @return HasMany<InstitutionMember, $this>
     */
    public function admins(): HasMany
    {
        return $this->hasMany(InstitutionMember::class)->where('role', InstitutionRole::SchoolAdmin);
    }

    /**
     * @return HasMany<LearnerGroup, $this>
     */
    public function groups(): HasMany
    {
        return $this->hasMany(LearnerGroup::class);
    }

    /**
     * @return BelongsToMany<Course, $this>
     */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'institution_course')
            ->using(InstitutionCourse::class)
            ->withPivot(['is_enabled', 'enabled_at', 'disabled_at', 'enabled_by'])
            ->withTimestamps()
            ->ordered();
    }

    /**
     * @return HasMany<SchoolRequest, $this>
     */
    public function schoolRequests(): HasMany
    {
        return $this->hasMany(SchoolRequest::class);
    }

    /**
     * Adds used_student_seats_count, used_teacher_seats_count, groups_count and
     * enabled_courses_count in one query, for lists.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withUsage(Builder $query): void
    {
        $query->withCount([
            'learners as used_student_seats_count' => fn (Builder $learners) => $learners->whereIn('status', self::SEAT_LEARNER_STATUSES),
            'members as used_teacher_seats_count' => fn (Builder $members) => $members
                ->where('role', InstitutionRole::Teacher)
                ->whereIn('status', self::SEAT_MEMBER_STATUSES),
            'members as used_staff_seats_count' => fn (Builder $members) => $members
                ->whereIn('role', InstitutionRole::assignableStaff())
                ->whereIn('status', self::SEAT_MEMBER_STATUSES),
            'groups',
            'courses as enabled_courses_count' => fn (Builder $courses) => $courses->where('institution_course.is_enabled', true),
        ]);
    }

    /**
     * Students that count against `student_seats` (rule 12).
     */
    public function usedStudentSeats(): int
    {
        return $this->learners()->whereIn('status', self::SEAT_LEARNER_STATUSES)->count();
    }

    /**
     * Teachers that count against `teacher_seats` (rule 12).
     */
    public function usedTeacherSeats(): int
    {
        return $this->members()
            ->where('role', InstitutionRole::Teacher)
            ->whereIn('status', self::SEAT_MEMBER_STATUSES)
            ->count();
    }

    /**
     * Staff (not the principal, not teachers) that count against `staff_seats`.
     */
    public function usedStaffSeats(): int
    {
        return $this->members()
            ->whereIn('role', InstitutionRole::assignableStaff())
            ->whereIn('status', self::SEAT_MEMBER_STATUSES)
            ->count();
    }
}
