<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Role of a school staff member.
 */
enum InstitutionRole: string
{
    use HasLabel;

    case SchoolAdmin = 'school_admin';
    case Teacher = 'teacher';
}
