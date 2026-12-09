<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * حالة استيراد الطلاب.
 */
enum StudentImportStatus: string
{
    use HasLabel;

    case Uploaded = 'uploaded';
    case Validated = 'validated';
    case FailedValidation = 'failed_validation';
    case Imported = 'imported';
}
