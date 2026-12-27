<?php

namespace App\Models;

use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Models\Concerns\Versioned;
use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A unit inside a division.
 */
#[Fillable(['course_version_id', 'uid', 'status', 'change_state', 'division_id', 'code', 'title', 'dominant_axis_id', 'sort_order', 'introduced_in_version_id', 'image_path'])]
class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'change_state' => ChangeState::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Division, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * @return BelongsTo<Axis, $this>
     */
    public function dominantAxis(): BelongsTo
    {
        return $this->belongsTo(Axis::class, 'dominant_axis_id');
    }

    /**
     * @return BelongsTo<CourseVersion, $this>
     */
    public function introducedInVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'introduced_in_version_id');
    }

    /**
     * @return HasMany<UnitOutcome, $this>
     */
    public function outcomes(): HasMany
    {
        return $this->hasMany(UnitOutcome::class);
    }

    /**
     * @return HasMany<Lesson, $this>
     */
    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class)->orderBy('sort_order');
    }

    /**
     * The unit's exam (at most one per unit in the course).
     *
     * @return HasOne<Exam, $this>
     */
    public function exam(): HasOne
    {
        return $this->hasOne(Exam::class, 'unit_uid', 'uid')
            ->where('scope', ExamScope::Unit);
    }
}
