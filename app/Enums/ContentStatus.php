<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Status of content rows, questions and exams.
 */
enum ContentStatus: string
{
    use HasLabel;

    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
