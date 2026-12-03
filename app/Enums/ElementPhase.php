<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Lesson phase an element belongs to.
 */
enum ElementPhase: string
{
    use HasLabel;

    case WarmUp = 'warm_up';
    case Presentation = 'presentation';
    case Practice = 'practice';
    case Application = 'application';
    case Closure = 'closure';
}
