<?php

namespace App\Models;

use Database\Factories\LearnerElementProgressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lesson element the student has finished.
 */
#[Fillable(['learner_id', 'course_id', 'lesson_uid', 'element_uid', 'completed_at'])]
class LearnerElementProgress extends Model
{
    /** @use HasFactory<LearnerElementProgressFactory> */
    use HasFactory;

    protected $table = 'learner_element_progress';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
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
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
