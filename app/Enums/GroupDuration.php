<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * A class group is permanent, or temporary until `expires_at` (then archived automatically).
 */
enum GroupDuration: string
{
    use HasLabel;

    case Permanent = 'permanent';
    case Temporary = 'temporary';
}
