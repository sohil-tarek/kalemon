<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Badge status: draft (مسودة), active (متاحة) or disabled (موقوفة). A disabled badge is no
 * longer awarded, but learners keep the ones they already earned.
 */
enum BadgeStatus: string
{
    use HasLabel;

    case Draft = 'draft';
    case Active = 'active';
    case Disabled = 'disabled';
}
