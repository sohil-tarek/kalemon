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
use Illuminate\Database\Eloquent\Relations\HasMany;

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
     * School grades this group covers. Empty when the school left the grade unset.
     *
     * @return HasMany<LearnerGroupGrade, $this>
     */
    public function grades(): HasMany
    {
        return $this->hasMany(LearnerGroupGrade::class)->orderBy('grade_level');
    }

    /**
     * Replaces the group's grades. `grade_level` stays the lowest grade, for older screens.
     *
     * @param  list<int>  $levels
     */
    public function syncGrades(array $levels): void
    {
        $levels = array_values(array_unique(array_map('intval', $levels)));
        sort($levels);

        $this->grades()->delete();
        foreach ($levels as $level) {
            $this->grades()->create(['grade_level' => $level]);
        }

        $this->forceFill(['grade_level' => $levels[0] ?? null])->save();
    }

    /**
     * @return list<int>
     */
    public function gradeLevels(): array
    {
        if ($this->relationLoaded('grades')) {
            return $this->grades->pluck('grade_level')->map(fn ($level): int => (int) $level)->all();
        }

        if ($this->grade_level === null) {
            return [];
        }

        $levels = $this->grades()->pluck('grade_level')->map(fn ($level): int => (int) $level)->all();

        return $levels !== [] ? $levels : [(int) $this->grade_level];
    }

    /**
     * Divisions of the group's course. Empty when the school left them unset.
     *
     * @return HasMany<LearnerGroupDivision, $this>
     */
    public function courseDivisions(): HasMany
    {
        return $this->hasMany(LearnerGroupDivision::class);
    }

    /**
     * @param  list<string>  $uids
     */
    public function syncDivisions(array $uids): void
    {
        $uids = array_values(array_unique($uids));

        $this->courseDivisions()->delete();
        foreach ($uids as $uid) {
            $this->courseDivisions()->create(['division_uid' => $uid]);
        }
    }

    /**
     * Published divisions of this group's course, in course order.
     *
     * @return list<array{uid: string, code: string, name: string}>
     */
    public function divisionCards(): array
    {
        $uids = $this->relationLoaded('courseDivisions')
            ? $this->courseDivisions->pluck('division_uid')
            : $this->courseDivisions()->pluck('division_uid');

        $versionId = $this->course?->published_version_id;
        if ($uids->isEmpty() || $versionId === null) {
            return [];
        }

        return Division::query()
            ->where('course_version_id', $versionId)
            ->whereIn('uid', $uids)
            ->orderBy('sort_order')
            ->get(['uid', 'code', 'name'])
            ->map(fn (Division $division): array => [
                'uid' => $division->uid,
                'code' => $division->code,
                'name' => $division->name,
            ])
            ->all();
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
