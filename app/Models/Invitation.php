<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An emailed invitation link, valid for 7 days (rule 13).
 */
#[Fillable(['email', 'invitee_type', 'invitable_type', 'invitable_id', 'institution_id', 'token_hash', 'status', 'expires_at', 'resent_count', 'last_sent_at', 'accepted_at', 'invited_by'])]
class Invitation extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invitee_type' => InviteeType::class,
            'status' => InvitationStatus::class,
            'expires_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function invitable(): MorphTo
    {
        return $this->morphTo();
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
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * Whether the invitation can no longer be accepted because of its age.
     */
    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
