<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Active / archived status (axes, content types).
 */
enum ActiveStatus: string
{
    use HasLabel;

    case Active = 'active';
    case Archived = 'archived';
}
