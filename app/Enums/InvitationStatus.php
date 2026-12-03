<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Invitation status.
 */
enum InvitationStatus: string
{
    use HasLabel;

    case Pending = 'pending';
    case Accepted = 'accepted';
    case Expired = 'expired';
    case Revoked = 'revoked';
}
