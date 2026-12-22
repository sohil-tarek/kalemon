<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['institution_id', 'member_id', 'course_id', 'lesson_id', 'upload_id', 'title', 'kind', 'url', 'published', 'school_library'])]
class TeacherResource extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }

    /**
     * @return BelongsToMany<LearnerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(LearnerGroup::class, 'teacher_resource_groups');
    }

    /**
     * @return BelongsTo<InstitutionMember, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(InstitutionMember::class, 'member_id');
    }
}
