<?php

namespace App\Models;

use Database\Factories\LearnerElementStartFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lesson element the student has opened. Opening is not completion.
 */
#[Fillable(['learner_id', 'course_id', 'lesson_uid', 'element_uid', 'started_at'])]
class LearnerElementStart extends Model
{
    /** @use HasFactory<LearnerElementStartFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }
}
