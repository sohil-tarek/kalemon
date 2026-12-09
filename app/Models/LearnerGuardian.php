<?php

namespace App\Models;

use App\Enums\GuardianLinkStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guardian ↔ student link, made by an invitation to the guardian's email or phone.
 */
#[Fillable(['learner_id', 'guardian_id', 'contact', 'contact_type', 'status', 'invitation_id', 'linked_at'])]
class LearnerGuardian extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => GuardianLinkStatus::class,
            'linked_at' => 'datetime',
        ];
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
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_id');
    }
}
