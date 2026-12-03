<?php

namespace App\Models;

use App\Enums\TeachingMode;
use Database\Factories\LearnerGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A class group inside a school (المجموعة).
 */
#[Fillable(['institution_id', 'course_id', 'name', 'teaching_mode'])]
class LearnerGroup extends Model
{
    /** @use HasFactory<LearnerGroupFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'teaching_mode' => TeachingMode::class,
        ];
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
        return $this->belongsToMany(InstitutionMember::class, 'learner_group_teacher');
    }
}
