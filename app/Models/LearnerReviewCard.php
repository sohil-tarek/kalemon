<?php

namespace App\Models;

use Database\Factories\LearnerReviewCardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One vocabulary word in a student's spaced-repetition queue.
 */
#[Fillable(['learner_id', 'vocabulary_item_id', 'interval_days', 'known_count', 'due_at', 'reviewed_at'])]
class LearnerReviewCard extends Model
{
    /** @use HasFactory<LearnerReviewCardFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interval_days' => 'integer',
            'known_count' => 'integer',
            'due_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }

    /**
     * @return BelongsTo<VocabularyItem, $this>
     */
    public function word(): BelongsTo
    {
        return $this->belongsTo(VocabularyItem::class, 'vocabulary_item_id');
    }
}
