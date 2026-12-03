<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Excel import goal.
 */
enum ImportGoal: string
{
    use HasLabel;

    case CreateCourse = 'create_course';
    case UpdateCourse = 'update_course';
}
