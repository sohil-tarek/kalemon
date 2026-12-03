<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * School request type.
 */
enum SchoolRequestType: string
{
    use HasLabel;

    case ContentReport = 'content_report';
    case Seats = 'seats';
    case Support = 'support';
}
