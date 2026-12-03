<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Teaching mode of a class group.
 */
enum TeachingMode: string
{
    use HasLabel;

    case SelfPaced = 'self_paced';
    case InClass = 'in_class';
    case Hybrid = 'hybrid';
}
