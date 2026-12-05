<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Course availability. An archived course is kept (read-only) and can be restored.
 */
enum CourseStatus: string
{
    use HasLabel;

    case Available = 'available';
    case UnderConstruction = 'under_construction';
    case Archived = 'archived';
}
