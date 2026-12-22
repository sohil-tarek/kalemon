<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['institution_id', 'grading_item_id', 'learner_id', 'learner_group_id', 'teacher_task_id', 'type', 'attempt', 'status', 'body', 'audio_url', 'duration_sec', 'grade', 'submitted_at', 'graded_at', 'graded_by'])]
class TeacherSubmission extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'duration_sec' => 'integer',
            'grade' => 'array',
            'submitted_at' => 'datetime',
            'graded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TeacherGradingItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(TeacherGradingItem::class, 'grading_item_id');
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }
}
