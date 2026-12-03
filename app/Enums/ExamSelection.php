<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How exam questions are chosen.
 */
enum ExamSelection: string
{
    use HasLabel;

    case AutoByOutcomes = 'auto_by_outcomes';
    case Manual = 'manual';
}
