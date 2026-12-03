<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Institution status.
 */
enum InstitutionStatus: string
{
    use HasLabel;

    case Active = 'active';
    case Trial = 'trial';
    case Suspended = 'suspended';
}
