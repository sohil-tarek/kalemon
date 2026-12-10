<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * How a school member was added: by hand, by invitation, from a CSV / XLSX file, or by the
 * Kalemon team's admin panel (school admins / principals).
 */
enum MemberSource: string
{
    use HasLabel;

    case Manual = 'manual';
    case Invite = 'invite';
    case CsvImport = 'csv_import';
    case PlatformPanel = 'platform_panel';
}
