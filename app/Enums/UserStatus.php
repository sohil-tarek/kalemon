<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Account / membership status.
 */
enum UserStatus: string
{
    use HasLabel;

    case Invited = 'invited';
    case Active = 'active';
    case Suspended = 'suspended';
}
