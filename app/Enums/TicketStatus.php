<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Support ticket status.
 */
enum TicketStatus: string
{
    use HasLabel;

    case Open = 'open';
    case Closed = 'closed';
}
