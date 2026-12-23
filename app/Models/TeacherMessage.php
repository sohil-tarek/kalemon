<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['teacher_thread_id', 'sender_user_id', 'direction', 'body', 'audio_url', 'duration_sec', 'original_locale', 'translation', 'delivered_locale', 'read_at'])]
class TeacherMessage extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'duration_sec' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TeacherThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(TeacherThread::class, 'teacher_thread_id');
    }
}
