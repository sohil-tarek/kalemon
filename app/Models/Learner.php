<?php

namespace App\Models;

use App\Enums\LearnerStatus;
use App\Enums\StudentSource;
use Database\Factories\LearnerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A school student (institution_id set) or an independent learner (institution_id null).
 */
#[Fillable(['user_id', 'institution_id', 'active_course_id', 'stars', 'gloss_lang', 'timezone', 'guardian_id', 'name', 'birth_year', 'is_adult', 'country_code', 'status', 'source', 'link_code_hash', 'link_code_expires_at', 'last_active_at'])]
class Learner extends Model
{
    /** @use HasFactory<LearnerFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => LearnerStatus::class,
            'source' => StudentSource::class,
            'link_code_expires_at' => 'datetime',
            'is_adult' => 'boolean',
            'birth_year' => 'integer',
            'last_active_at' => 'datetime',
            'stars' => 'integer',
            'active_course_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_id');
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    /**
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * @return BelongsToMany<LearnerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(LearnerGroup::class, 'learner_group_learner');
    }

    /**
     * @return HasMany<ExamAttempt, $this>
     */
    public function examAttempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    /**
     * @return HasMany<OutcomeMastery, $this>
     */
    public function mastery(): HasMany
    {
        return $this->hasMany(OutcomeMastery::class);
    }

    /**
     * Guardian links made by the school (invited or linked).
     *
     * @return HasMany<LearnerGuardian, $this>
     */
    public function guardianLinks(): HasMany
    {
        return $this->hasMany(LearnerGuardian::class);
    }

    /**
     * Whether the learner signed up directly with the platform.
     */
    public function isIndependent(): bool
    {
        return $this->institution_id === null;
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function activeCourse(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'active_course_id');
    }
}
