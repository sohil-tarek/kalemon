<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['institution_id', 'member_id', 'course_id', 'lesson_id', 'title', 'kind', 'duration_min', 'questions', 'published', 'closes_at'])]
class TeacherQuiz extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'published' => 'boolean',
            'duration_min' => 'integer',
            'closes_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsToMany<LearnerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(LearnerGroup::class, 'teacher_quiz_groups');
    }
}
