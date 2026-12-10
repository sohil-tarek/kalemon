<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * What part of the school a staff member covers: the whole school, some grades, a stage, or
 * some courses. Stored structured so permissions can be enforced by it later.
 */
enum StaffScopeType: string
{
    use HasLabel;

    case WholeSchool = 'whole_school';
    case Grades = 'grades';
    case Stage = 'stage';
    case Courses = 'courses';
}
