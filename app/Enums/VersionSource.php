<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How a course version was created.
 */
enum VersionSource: string
{
    use HasLabel;

    case Manual = 'manual';
    case ExcelImport = 'excel_import';
}
