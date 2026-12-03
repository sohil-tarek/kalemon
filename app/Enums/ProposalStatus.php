<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Content-type proposal status.
 */
enum ProposalStatus: string
{
    use HasLabel;

    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
