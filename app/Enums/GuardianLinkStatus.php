<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * حالة ربط ولي الأمر.
 */
enum GuardianLinkStatus: string
{
    use HasLabel;

    case Invited = 'invited';
    case Linked = 'linked';
}
