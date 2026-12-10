<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A certificate (شهادة) given to a school student. `template` is a snapshot taken when it was
 * issued, so later template changes never alter a certificate already issued or shared.
 */
#[Fillable(['institution_id', 'learner_id', 'learner_group_id', 'student_name', 'group_name', 'course_id', 'division_uid', 'type', 'title', 'description', 'issued_by_type', 'issued_by', 'approval_status', 'rejection_note', 'decided_by', 'decided_at', 'issued_at', 'status', 'template', 'share_token', 'revoked_at', 'revoked_by', 'revoke_reason'])]
class Certificate extends Model
{
    public const TYPES = ['level_completion', 'course_completion', 'excellence'];

    /** Short names used by filters and stats. */
    public const SHORT = ['level' => 'level_completion', 'course' => 'course_completion', 'excellence' => 'excellence'];

    public const STATUS_RANK = ['new' => 0, 'downloaded' => 1, 'shared' => 2];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'template' => 'array',
            'decided_at' => 'datetime',
            'issued_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Issued and in force (what students, guardians and the list see).
     *
     * @param  Builder<static>  $query
     */
    public function scopeIssued(Builder $query): void
    {
        $query->where('approval_status', 'approved')->whereNotNull('issued_at')->whereNull('revoked_at');
    }

    /**
     * @return BelongsTo<Learner, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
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
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * @return HasMany<CertificateEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(CertificateEvent::class);
    }

    public function isIssued(): bool
    {
        return $this->approval_status === 'approved' && $this->issued_at !== null && $this->revoked_at === null;
    }

    public function shareUrl(): ?string
    {
        return $this->share_token === null ? null : rtrim((string) config('kalemon.portal_frontend_url'), '/').'/c/'.$this->share_token;
    }
}
