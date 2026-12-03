<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Platform team role.
 */
enum PlatformRole: string
{
    use HasLabel;

    case Owner = 'owner';
    case CentralContentEditor = 'central_content_editor';
    case TechnicalSupport = 'technical_support';
    case PlatformAnalytics = 'platform_analytics';
}
