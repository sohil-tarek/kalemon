<?php

namespace App\Models;

use App\Enums\GroupDuration;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use Database\Factories\LearnerGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A class group inside a school (المجموعة).
 */
#[Fillable(['institution_id', 'course_id', 'name', 'promo_code', 'teaching_mode', 'grade_level', 'duration_type', 'expires_at', 'archived_at', 'created_by'])]
class LearnerGroup extends Model
{
    /** @use HasFactory<LearnerGroupFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (LearnerGroup $group): void {
            if ($group->promo_code === null || $group->promo_code === '') {
                $group->promo_code = self::freshPromoCode();
            }
        });
    }

    /**
     * A short code the school can read out. Letters and digits that are easy to confuse are left out.
     */
    public static function freshPromoCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (self::query()->where('promo_code', $code)->exists());

        return $code;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'teaching_mode' => TeachingMode::class,
            'grade_level' => 'integer',
            'duration_type' => GroupDuration::class,
            'expires_at' => 'date',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * Not archived.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('learner_groups.archived_at');
    }

    /**
     * active | needs_teacher | archived. needs_teacher is worked out (no lead teacher), never stored.
     */
    public function status(): string
    {
        if ($this->archived_at !== null) {
            return 'archived';
        }

        return $this->leadTeacher() === null ? 'needs_teacher' : 'active';
    }

    public function leadTeacher(): ?InstitutionMember
    {
        return $this->teachers->first(fn (InstitutionMember $t): bool => $t->pivot->role === GroupTeacherRole::Lead->value);
    }

    public function assistantTeacher(): ?InstitutionMember
    {
        return $this->teachers->first(fn (InstitutionMember $t): bool => $t->pivot->role === GroupTeacherRole::Assistant->value);
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsToMany<Learner, $this>
     */
    public function learners(): BelongsToMany
    {
        return $this->belongsToMany(Learner::class, 'learner_group_learner');
    }

    /**
     * @return BelongsToMany<InstitutionMember, $this>
     */
    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(InstitutionMember::class, 'learner_group_teacher')->withPivot('role');
    }
}
