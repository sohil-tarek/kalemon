<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\User;

/**
 * The audit log is the owner's, and nobody can change it (rule 19).
 */
class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }
}
