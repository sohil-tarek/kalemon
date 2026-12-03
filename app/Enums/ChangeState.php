<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * What happened to a row in the current draft.
 */
enum ChangeState: string
{
    use HasLabel;

    case Unchanged = 'unchanged';
    case Added = 'added';
    case Modified = 'modified';
}
