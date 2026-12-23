<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['institution_id', 'teacher_member_id', 'learner_group_id', 'participant_role', 'participant_user_id', 'learner_id', 'subject', 'request_read_receipt', 'teacher_read_at', 'student_read_at', 'last_message_at'])]
class TeacherThread extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request_read_receipt' => 'boolean',
            'teacher_read_at' => 'datetime',
            'student_read_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<TeacherMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(TeacherMessage::class);
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'participant_user_id');
    }

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }
}
