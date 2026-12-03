<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Course audience.
 */
enum CourseCategory: string
{
    use HasLabel;

    case ChildrenOnly = 'children_only';
    case AllAges = 'all_ages';
    case Adults = 'adults';
}
