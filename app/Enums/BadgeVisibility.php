<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Where a badge shows up (ظهور الشارة).
 */
enum BadgeVisibility: string
{
    use HasLabel;

    case Bareq = 'bareq';
    case Levels = 'levels';
    case K12 = 'k12';
    case Manabet = 'manabet';
    case Noor = 'noor';
}
