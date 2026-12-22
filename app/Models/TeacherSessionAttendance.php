<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['teacher_session_id', 'learner_id', 'status', 'note', 'watched_recording_at'])]
class TeacherSessionAttendance extends Model
{
    protected $table = 'teacher_session_attendance';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['watched_recording_at' => 'datetime'];
    }
}
