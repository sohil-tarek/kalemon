<?php

namespace App\Models;

use App\Enums\ActiveStatus;
use Database\Factories\AxisFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A skill axis of a course (L, P, R, W, I, T). Not versioned.
 */
#[Fillable(['course_id', 'code', 'name', 'color', 'sort_order', 'status'])]
class Axis extends Model
{
    /** @use HasFactory<AxisFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ActiveStatus::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return HasMany<UnitOutcome, $this>
     */
    public function unitOutcomes(): HasMany
    {
        return $this->hasMany(UnitOutcome::class);
    }
}
