<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Course version status.
 */
enum VersionStatus: string
{
    use HasLabel;

    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
