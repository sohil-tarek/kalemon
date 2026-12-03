<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Course availability.
 */
enum CourseStatus: string
{
    use HasLabel;

    case Available = 'available';
    case UnderConstruction = 'under_construction';
}
