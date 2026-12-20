<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * The side of a matching / drag-and-drop pair: first (الطرف الأول / العنصر) or second
 * (الطرف الثاني / المكان). The learner sees the second sides shuffled.
 */
enum PairSide: string
{
    use HasLabel;

    case First = 'first';
    case Second = 'second';
}
