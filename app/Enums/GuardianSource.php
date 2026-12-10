<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How a guardian joined a school's list: added by hand, invited from the students page,
 * imported from a file, or linked themselves with a student's link code.
 */
enum GuardianSource: string
{
    use HasLabel;

    case Manual = 'manual';
    case LinkInvite = 'link_invite';
    case Import = 'import';
    case LinkCode = 'link_code';
}
