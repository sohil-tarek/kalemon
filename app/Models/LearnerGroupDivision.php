<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One course division (level, grade or stage) covered by a class group.
 */
#[Fillable(['learner_group_id', 'division_uid'])]
class LearnerGroupDivision extends Model
{
    public $timestamps = false;

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }
}
