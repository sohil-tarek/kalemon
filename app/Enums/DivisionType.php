<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How a course is divided.
 */
enum DivisionType: string
{
    use HasLabel;

    case Levels = 'levels';
    case Grades = 'grades';
    case Stages = 'stages';
    case Custom = 'custom';
}
