<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Who an invitation is for.
 */
enum InviteeType: string
{
    use HasLabel;

    case PlatformUser = 'platform_user';
    case SchoolAdmin = 'school_admin';
    case Teacher = 'teacher';
    case Learner = 'learner';
    case Guardian = 'guardian';
}
