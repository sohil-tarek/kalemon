<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Learner status.
 */
enum LearnerStatus: string
{
    use HasLabel;

    case Active = 'active';
    case PendingInvite = 'pending_invite';
    case Inactive = 'inactive';
    case Suspended = 'suspended';
}
