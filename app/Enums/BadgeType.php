<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Badge kind (نوع الشارة): effort, learning behaviour or completion.
 */
enum BadgeType: string
{
    use HasLabel;

    case Effort = 'effort';
    case LearningBehavior = 'learning_behavior';
    case Completion = 'completion';
}
