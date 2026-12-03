<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Account type.
 */
enum UserType: string
{
    use HasLabel;

    case Platform = 'platform';
    case School = 'school';
    case Learner = 'learner';
    case Guardian = 'guardian';
}
