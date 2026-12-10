<?php

namespace App\Models;

use App\Enums\GuardianSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guardian on one school's parents list. `status` disabled cuts the guardian off from that
 * school's students at once (other schools are not affected).
 */
#[Fillable(['institution_id', 'guardian_id', 'source', 'status', 'created_by'])]
class InstitutionGuardian extends Model
{
    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['source' => GuardianSource::class];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_id');
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }
}
