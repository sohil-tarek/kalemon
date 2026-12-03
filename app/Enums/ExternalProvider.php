<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * External video provider.
 */
enum ExternalProvider: string
{
    use HasLabel;

    case Youtube = 'youtube';
    case Vimeo = 'vimeo';
}
