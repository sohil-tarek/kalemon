<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How a school member (teacher) was added: by hand, by invitation, or from a CSV / XLSX file.
 */
enum MemberSource: string
{
    use HasLabel;

    case Manual = 'manual';
    case Invite = 'invite';
    case CsvImport = 'csv_import';
}
