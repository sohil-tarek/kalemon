<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['teacher_task_id', 'learner_id', 'state', 'opened_at', 'completed_at'])]
class TeacherTaskProgress extends Model
{
    protected $table = 'teacher_task_progress';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
