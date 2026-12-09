<?php

namespace App\Models;

use App\Enums\InstitutionRole;
use App\Enums\MemberSource;
use App\Enums\UserStatus;
use Database\Factories\InstitutionMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A school admin or teacher inside one institution.
 */
#[Fillable(['institution_id', 'user_id', 'role', 'status', 'is_supervisor', 'source', 'pending_grading_count'])]
class InstitutionMember extends Model
{
    /** @use HasFactory<InstitutionMemberFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => InstitutionRole::class,
            'status' => UserStatus::class,
            'is_supervisor' => 'boolean',
            'source' => MemberSource::class,
            'pending_grading_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<LearnerGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(LearnerGroup::class, 'learner_group_teacher');
    }

    /**
     * The courses this teacher teaches (chosen on the teachers page; groups add theirs).
     *
     * @return BelongsToMany<Course, $this>
     */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'institution_member_course');
    }
}
