<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * What an exam covers.
 */
enum ExamScope: string
{
    use HasLabel;

    case Lesson = 'lesson';
    case Unit = 'unit';
    case Division = 'division';
}
