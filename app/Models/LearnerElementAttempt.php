<?php

namespace App\Models;

use Database\Factories\LearnerElementAttemptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One quiz, recording, writing or game attempt on a lesson element.
 */
#[Fillable(['learner_id', 'course_id', 'lesson_uid', 'element_uid', 'exam_id', 'kind', 'payload', 'results', 'score', 'passed'])]
class LearnerElementAttempt extends Model
{
    /** @use HasFactory<LearnerElementAttemptFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'results' => 'array',
            'score' => 'decimal:2',
            'passed' => 'boolean',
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

    /**
     * The exam of a quiz attempt.
     *
     * @return BelongsTo<Exam, $this>
     */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }
}
