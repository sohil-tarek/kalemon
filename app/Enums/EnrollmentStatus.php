<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Enrollment status.
 */
enum EnrollmentStatus: string
{
    use HasLabel;

    case Active = 'active';
    case Archived = 'archived';
}
