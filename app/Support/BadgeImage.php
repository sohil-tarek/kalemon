<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Checks a badge image: a square PNG or SVG of at least 512 px. SVGs with scripts, event
 * handlers, javascript: links or embedded HTML are refused, because the file is served publicly.
 */
class BadgeImage
{
    public const MIN_SIZE = 512;

    public const MAX_KB = 2048;

    /**
     * The problem key (lang/{locale}/badges.php → image.*), or null when the image is fine.
     */
    public static function problem(UploadedFile $file): ?string
    {
        $size = self::isSvg($file) ? self::svgSize($file) : self::pngSize($file);

        if ($size === 'unsafe') {
            return 'unsafe_svg';
        }

        if ($size === null) {
            return 'unreadable';
        }

        [$width, $height] = $size;

        if (abs($width - $height) > 0.5) {
            return 'not_square';
        }

        return $width + 0.5 < self::MIN_SIZE ? 'too_small' : null;
    }

    public static function isSvg(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'svg'
            || in_array($file->getMimeType(), ['image/svg+xml', 'image/svg'], true);
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private static function pngSize(UploadedFile $file): ?array
    {
        $info = @getimagesize($file->getRealPath());

        return $info !== false && ($info[2] ?? null) === IMAGETYPE_PNG ? [(float) $info[0], (float) $info[1]] : null;
    }

    /**
     * Width and height from the root <svg> (width/height, else viewBox), "unsafe", or null.
     *
     * @return array{0: float, 1: float}|'unsafe'|null
     */
    private static function svgSize(UploadedFile $file): array|string|null
    {
        $xml = (string) file_get_contents($file->getRealPath());

        if (preg_match('/<\s*(script|foreignObject|iframe|embed|object)\b|\son[a-z]+\s*=|javascript:|<!ENTITY/i', $xml) === 1) {
            return 'unsafe';
        }

        if (preg_match('/<svg\b[^>]*>/is', $xml, $root) !== 1) {
            return null;
        }

        $attribute = function (string $name) use ($root): ?string {
            return preg_match('/\s'.$name.'\s*=\s*["\']([^"\']*)["\']/i', $root[0], $m) === 1 ? trim($m[1]) : null;
        };

        $length = fn (?string $value): ?float => $value !== null && preg_match('/^([0-9]*\.?[0-9]+)\s*(px)?$/i', $value, $m) === 1 ? (float) $m[1] : null;

        $width = $length($attribute('width'));
        $height = $length($attribute('height'));

        if ($width === null || $height === null) {
            $box = preg_split('/[\s,]+/', (string) $attribute('viewBox'), -1, PREG_SPLIT_NO_EMPTY);

            if (count($box) !== 4) {
                return null;
            }

            [$width, $height] = [(float) $box[2], (float) $box[3]];
        }

        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }
}
