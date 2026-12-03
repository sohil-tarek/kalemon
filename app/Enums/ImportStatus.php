<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Excel import status.
 */
enum ImportStatus: string
{
    use HasLabel;

    case Uploaded = 'uploaded';
    case Validated = 'validated';
    case FailedValidation = 'failed_validation';
    case Imported = 'imported';
}
