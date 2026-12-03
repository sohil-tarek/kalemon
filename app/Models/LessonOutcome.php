<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Models\Concerns\Versioned;
use Database\Factories\LessonOutcomeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A lesson outcome that feeds one unit outcome (its axis comes from there).
 */
#[Fillable(['course_version_id', 'uid', 'status', 'lesson_id', 'unit_outcome_id', 'number', 'text'])]
class LessonOutcome extends Model
{
    /** @use HasFactory<LessonOutcomeFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'number' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * @return BelongsTo<UnitOutcome, $this>
     */
    public function unitOutcome(): BelongsTo
    {
        return $this->belongsTo(UnitOutcome::class);
    }

    /**
     * @return HasMany<LessonElement, $this>
     */
    public function elements(): HasMany
    {
        return $this->hasMany(LessonElement::class);
    }
}
