<?php

namespace App\Services\Portal;

use Illuminate\Support\Carbon;

/**
 * Timezone options and logo limits for the school settings screen, from config/school_settings.php.
 */
class SchoolSettingsCatalog
{
    /**
     * @return list<array{value: string, label: string, utcOffset: string}>
     */
    public static function timezones(): array
    {
        return array_map(
            fn (array $zone): array => self::timezone($zone['value'], $zone['label']),
            config('school_settings.timezones'),
        );
    }

    /**
     * @return list<string>
     */
    public static function timezoneIds(): array
    {
        return array_column(config('school_settings.timezones'), 'value');
    }

    /**
     * The stored zone, labelled from the catalog when it is one of the options.
     *
     * @return array{value: string, label: string, utcOffset: string}
     */
    public static function timezoneFor(?string $value): array
    {
        $value = $value !== null && $value !== '' ? $value : (string) config('app.timezone');
        $known = collect(config('school_settings.timezones'))->firstWhere('value', $value);

        return self::timezone($value, is_array($known) ? $known['label'] : $value);
    }

    public static function maxLogoBytes(): int
    {
        return (int) config('school_settings.logo.max_bytes');
    }

    public static function minPngPixels(): int
    {
        return (int) config('school_settings.logo.min_png_px');
    }

    public static function squareTolerance(): float
    {
        return (float) config('school_settings.logo.square_tolerance');
    }

    public static function logoDisk(): string
    {
        return (string) config('school_settings.logo.disk');
    }

    /**
     * @return array{value: string, label: string, utcOffset: string}
     */
    private static function timezone(string $value, string $city): array
    {
        $offset = Carbon::now($value)->format('P');

        return [
            'value' => $value,
            'label' => $city.' (UTC'.self::compactOffset($offset).')',
            'utcOffset' => $offset,
        ];
    }

    /**
     * +08:00 → +8, +00:00 → +0, +05:30 → +5:30.
     */
    private static function compactOffset(string $offset): string
    {
        if (preg_match('/^([+-])(\d{2}):(\d{2})$/', $offset, $match) !== 1) {
            return $offset;
        }

        $text = $match[1].(int) $match[2];

        return (int) $match[3] === 0 ? $text : $text.':'.$match[3];
    }
}
