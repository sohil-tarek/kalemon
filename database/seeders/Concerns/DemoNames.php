<?php

namespace Database\Seeders\Concerns;

/**
 * Fixed Arabic demo names, so demo seeding never needs Faker (a dev-only package that is
 * not installed in production images).
 */
trait DemoNames
{
    /** @var list<string> */
    private const FIRST_NAMES = [
        'آدم', 'ليان', 'يوسف', 'مريم', 'عمر', 'سارة', 'خالد', 'نور', 'زيد', 'هدى',
        'علي', 'رهف', 'سليم', 'جنى', 'حمزة', 'تالا', 'مازن', 'لين', 'فارس', 'دانة',
    ];

    /** @var list<string> */
    private const FAMILY_NAMES = [
        'الحسيني', 'العلي', 'المنصوري', 'الكبيسي', 'السالم', 'حدّاد', 'النعيمي', 'الشامي',
        'البكري', 'الزهراني',
    ];

    /**
     * The n-th demo name (deterministic, so re-running produces the same names).
     */
    private function demoName(int $index): string
    {
        return self::FIRST_NAMES[$index % count(self::FIRST_NAMES)].' '
            .self::FAMILY_NAMES[intdiv($index, count(self::FIRST_NAMES)) % count(self::FAMILY_NAMES)];
    }

    /**
     * A birth year for a child aged 6–12, varying with the index.
     */
    private function childBirthYear(int $index): int
    {
        return (int) now()->format('Y') - (6 + $index % 7);
    }
}
