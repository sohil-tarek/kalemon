<?php

namespace App\Models;

use Database\Factories\LearnerCanDoRatingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a student rated a Can-Do after the celebration screen.
 */
#[Fillable(['learner_id', 'lesson_outcome_uid', 'rating'])]
class LearnerCanDoRating extends Model
{
    /** @use HasFactory<LearnerCanDoRatingFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }
}
