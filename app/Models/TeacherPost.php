<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['institution_id', 'learner_group_id', 'author_member_id', 'body', 'type', 'to_guardians'])]
class TeacherPost extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['to_guardians' => 'boolean'];
    }

    /**
     * @return BelongsTo<LearnerGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LearnerGroup::class, 'learner_group_id');
    }

    /**
     * @return BelongsTo<InstitutionMember, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(InstitutionMember::class, 'author_member_id');
    }
}
