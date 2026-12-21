<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One school grade (1–12) covered by a class group.
 */
#[Fillable(['learner_group_id', 'grade_level'])]
class LearnerGroupGrade extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'grade_level' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }
}
