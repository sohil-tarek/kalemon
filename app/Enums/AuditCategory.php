<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Audit log category.
 */
enum AuditCategory: string
{
    use HasLabel;

    case Content = 'content';
    case Institutions = 'institutions';
    case Access = 'access';
    case Team = 'team';
}
