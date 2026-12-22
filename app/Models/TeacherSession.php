<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['institution_id', 'learner_group_id', 'created_by_member_id', 'series_id', 'title', 'start_at', 'end_at', 'mode', 'room', 'recorded', 'join_url', 'recording_url'])]
class TeacherSession extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'recorded' => 'boolean',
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
     * @return HasMany<TeacherSessionAttendance, $this>
     */
    public function attendance(): HasMany
    {
        return $this->hasMany(TeacherSessionAttendance::class);
    }

    public function state(): string
    {
        $now = now();
        if ($now->lt($this->start_at)) {
            return 'upcoming';
        }
        if ($now->lte($this->end_at)) {
            return 'live';
        }

        return 'ended';
    }
}
