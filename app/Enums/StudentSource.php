<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * مصدر الطالب.
 */
enum StudentSource: string
{
    use HasLabel;

    case Manual = 'manual';
    case Import = 'import';
    case PromoCode = 'promo_code';
}
