<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Models\Concerns\Versioned;
use Database\Factories\UnitOutcomeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A learning outcome of a unit; at most one per axis (rule 2).
 */
#[Fillable(['course_version_id', 'uid', 'status', 'unit_id', 'axis_id', 'code', 'text'])]
class UnitOutcome extends Model
{
    /** @use HasFactory<UnitOutcomeFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<Axis, $this>
     */
    public function axis(): BelongsTo
    {
        return $this->belongsTo(Axis::class);
    }

    /**
     * @return HasMany<LessonOutcome, $this>
     */
    public function lessonOutcomes(): HasMany
    {
        return $this->hasMany(LessonOutcome::class);
    }

    /**
     * Outcomes that no lesson outcome feeds — a warning, not a blocker (rule 3).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function gaps(Builder $query): void
    {
        $query->whereDoesntHave('lessonOutcomes');
    }
}
