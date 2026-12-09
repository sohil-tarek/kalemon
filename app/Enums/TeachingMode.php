<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Teaching mode of a class group.
 */
enum TeachingMode: string
{
    use HasLabel;

    case SelfPaced = 'self_paced';
    case InClass = 'in_class';
    case Hybrid = 'hybrid';

    /**
     * The name the school portal uses: class (داخل الفصل), hybrid (مدمج), self (ذاتي).
     */
    public function portalValue(): string
    {
        return match ($this) {
            self::InClass => 'class',
            self::Hybrid => 'hybrid',
            self::SelfPaced => 'self',
        };
    }

    public static function fromPortal(string $value): ?self
    {
        return match ($value) {
            'class' => self::InClass,
            'hybrid' => self::Hybrid,
            'self' => self::SelfPaced,
            default => null,
        };
    }
}
