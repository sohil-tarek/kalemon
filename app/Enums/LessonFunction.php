<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Lesson function.
 */
enum LessonFunction: string
{
    use HasLabel;

    case Core = 'core';
    case Enrichment = 'enrichment';
}
