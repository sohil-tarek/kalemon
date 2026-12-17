<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Media asset kind.
 */
enum MediaKind: string
{
    use HasLabel;

    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case Archive = 'archive';
    case Transcript = 'transcript';
    case Xlsx = 'xlsx';
}
