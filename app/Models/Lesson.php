<?php

namespace App\Models;

use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\LessonFunction;
use App\Models\Concerns\Versioned;
use Database\Factories\LessonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A lesson inside a unit.
 */
#[Fillable(['course_version_id', 'uid', 'status', 'change_state', 'unit_id', 'code', 'title', 'function', 'sort_order', 'image_path'])]
class Lesson extends Model
{
    /** @use HasFactory<LessonFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'change_state' => ChangeState::class,
            'function' => LessonFunction::class,
            'sort_order' => 'integer',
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
     * @return HasMany<LessonOutcome, $this>
     */
    public function outcomes(): HasMany
    {
        return $this->hasMany(LessonOutcome::class)->orderBy('number');
    }

    /**
     * @return HasMany<LessonElement, $this>
     */
    public function elements(): HasMany
    {
        return $this->hasMany(LessonElement::class)->orderBy('sort_order');
    }
}
