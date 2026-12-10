<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A badge of one school (origin «المدرسة»): added by the school's administration (approved at
 * once) or uploaded by one of its teachers (pending / approved / rejected per the school policy).
 * Platform (Kalemon) badges are App\Models\Badge; a school can only stop those.
 */
#[Fillable(['institution_id', 'name', 'criteria', 'color', 'image_url', 'status', 'approval_status', 'rejection_note', 'uploaded_by_member_id', 'no_real_faces_pledge', 'created_by', 'decided_by', 'decided_at'])]
class SchoolBadge extends Model
{
    use SoftDeletes;

    public const AVAILABLE = 'available';

    public const STOPPED = 'stopped';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'no_real_faces_pledge' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<InstitutionMember, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(InstitutionMember::class, 'uploaded_by_member_id');
    }

    /**
     * @return HasMany<BadgeAward, $this>
     */
    public function awards(): HasMany
    {
        return $this->hasMany(BadgeAward::class);
    }

    /** Students see it and teachers can award it. */
    public function isUsable(): bool
    {
        return $this->approval_status === self::APPROVED && $this->status === self::AVAILABLE && ! $this->trashed();
    }
}
