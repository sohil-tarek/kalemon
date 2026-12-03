<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * School request status.
 */
enum SchoolRequestStatus: string
{
    use HasLabel;

    case Open = 'open';
    case Done = 'done';
    case Rejected = 'rejected';
}
