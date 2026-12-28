<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['institution_id', 'member_id', 'course_id', 'lesson_id', 'title', 'prompt', 'prompt_audio_upload_id', 'prompt_example_upload_id', 'response_types', 'limits', 'grading_mode', 'max_attempts', 'counts_toward_mastery', 'skill', 'after_item_id', 'published'])]
class TeacherGradingItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_types' => 'array',
            'limits' => 'array',
            'max_attempts' => 'integer',
            'counts_toward_mastery' => 'boolean',
            'published' => 'boolean',
        ];
    }

    /**
     * @return HasMany<TeacherGradingCriterion, $this>
     */
    public function criteria(): HasMany
    {
        return $this->hasMany(TeacherGradingCriterion::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<LearnerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(LearnerGroup::class, 'teacher_grading_item_groups');
    }

    /**
     * @return HasMany<TeacherSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(TeacherSubmission::class, 'grading_item_id');
    }
}
