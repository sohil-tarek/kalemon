<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['institution_id', 'learner_group_id', 'created_by_member_id', 'item_id', 'item_kind', 'title', 'kind', 'audience', 'start_at', 'due_at'])]
class TeacherTask extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'due_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }

    /**
     * @return BelongsToMany<Learner, $this>
     */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Learner::class, 'teacher_task_students');
    }

    /**
     * @return HasMany<TeacherTaskProgress, $this>
     */
    public function progress(): HasMany
    {
        return $this->hasMany(TeacherTaskProgress::class);
    }
}
