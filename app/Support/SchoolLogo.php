<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Services\Portal\SchoolSettingsCatalog;
use Illuminate\Http\Testing\File as TestingFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * School logo: PNG or a sanitized SVG, stored privately and served with a locked-down response
 * so the uploaded file is never published raw from the application origin.
 */
class SchoolLogo
{
    /**
     * @return array{disk: string, path: string, fileName: string, sizeBytes: int}
     */
    public static function store(UploadedFile $file): array
    {
        $bytes = self::bytes($file);
        $extension = self::extension($file, $bytes);
        $disk = SchoolSettingsCatalog::logoDisk();
        $path = 'school-logos/'.Str::uuid().'.'.$extension;
        Storage::disk($disk)->put($path, $bytes);

        return [
            'disk' => $disk,
            'path' => $path,
            'fileName' => self::fileName($file, $extension),
            'sizeBytes' => strlen($bytes),
        ];
    }

    public static function delete(?string $disk, ?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk($disk ?: SchoolSettingsCatalog::logoDisk())->delete($path);
        }
    }

    /**
     * @return array{url: ?string, fileName: ?string, sizeBytes: ?int, initial: string}
     */
    public static function present(Institution $school): array
    {
        $file = $school->logo_path !== null ? basename($school->logo_path) : null;

        return [
            'url' => $file === null ? null : route('v1.school-logos.show', ['institution' => $school->id, 'file' => $file]),
            'fileName' => $school->logo_file_name,
            'sizeBytes' => $school->logo_size_bytes,
            'initial' => self::initial($school->name),
        ];
    }

    public static function response(Institution $school, string $file): Response
    {
        $path = (string) $school->logo_path;
        $disk = $school->logo_disk ?: SchoolSettingsCatalog::logoDisk();

        if ($path === '' || ! hash_equals(basename($path), $file) || ! Storage::disk($disk)->exists($path)) {
            abort(404);
        }

        $svg = str_ends_with(strtolower($file), '.svg');
        $downloadName = str_replace(['"', "\r", "\n"], '', (string) ($school->logo_file_name ?: $file));

        return response(Storage::disk($disk)->get($path), 200, [
            'Content-Type' => $svg ? 'image/svg+xml; charset=UTF-8' : 'image/png',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$downloadName.'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public static function initial(string $name): string
    {
        $name = trim($name);

        return $name === '' ? 'م' : mb_substr($name, 0, 1);
    }

    private static function bytes(UploadedFile $file): string
    {
        if ($file->getSize() > SchoolSettingsCatalog::maxLogoBytes()) {
            throw BusinessRuleException::make('LOGO_TOO_LARGE', 413, ['field' => 'logo']);
        }

        $raw = self::contents($file);
        if ($raw === false || $raw === '') {
            throw BusinessRuleException::make('LOGO_UNREADABLE', 422, ['field' => 'logo']);
        }

        if (self::isSvg($file, $raw)) {
            return self::svg($raw);
        }

        if (! self::isPng($file, $raw)) {
            throw BusinessRuleException::make('UNSUPPORTED_LOGO_FORMAT', 415, ['field' => 'logo']);
        }

        $info = @getimagesizefromstring($raw);
        if ($info === false || ($info[2] ?? null) !== IMAGETYPE_PNG) {
            throw BusinessRuleException::make('UNSUPPORTED_LOGO_FORMAT', 415, ['field' => 'logo']);
        }

        self::assertSquare((float) $info[0], (float) $info[1], true);

        return $raw;
    }

    private static function svg(string $raw): string
    {
        [$width, $height] = self::svgSize($raw);
        self::assertSquare($width, $height, false);

        $clean = SvgSanitizer::clean($raw);
        if ($clean === null) {
            throw BusinessRuleException::make('LOGO_UNSAFE', 422, ['field' => 'logo']);
        }

        return $clean;
    }

    private static function assertSquare(float $width, float $height, bool $png): void
    {
        $max = max($width, $height);
        if ($width <= 0 || $height <= 0 || $max <= 0) {
            throw BusinessRuleException::make('LOGO_UNREADABLE', 422, ['field' => 'logo']);
        }

        if (abs($width - $height) / $max > SchoolSettingsCatalog::squareTolerance()) {
            throw BusinessRuleException::make('LOGO_NOT_SQUARE', 422, ['field' => 'logo']);
        }

        if ($png && $width + 0.5 < SchoolSettingsCatalog::minPngPixels()) {
            throw BusinessRuleException::make('LOGO_TOO_SMALL', 422, ['field' => 'logo']);
        }
    }

    /**
     * @return array{0: float, 1: float}
     */
    private static function svgSize(string $xml): array
    {
        if (preg_match('/<svg\b[^>]*>/is', $xml, $root) !== 1) {
            throw BusinessRuleException::make('UNSUPPORTED_LOGO_FORMAT', 415, ['field' => 'logo']);
        }

        $attribute = function (string $name) use ($root): ?string {
            return preg_match('/\s'.$name.'\s*=\s*["\']([^"\']*)["\']/i', $root[0], $match) === 1 ? trim($match[1]) : null;
        };
        $length = fn (?string $value): ?float => $value !== null && preg_match('/^([0-9]*\.?[0-9]+)\s*(px)?$/i', $value, $match) === 1
            ? (float) $match[1]
            : null;

        $width = $length($attribute('width'));
        $height = $length($attribute('height'));

        if ($width === null || $height === null) {
            $box = preg_split('/[\s,]+/', (string) $attribute('viewBox'), -1, PREG_SPLIT_NO_EMPTY);
            if (count($box) !== 4) {
                throw BusinessRuleException::make('LOGO_UNREADABLE', 422, ['field' => 'logo']);
            }
            $width = (float) $box[2];
            $height = (float) $box[3];
        }

        return [$width, $height];
    }

    private static function isSvg(UploadedFile $file, string $raw): bool
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $mime = (string) $file->getMimeType();

        return $extension === 'svg' || str_contains($mime, 'svg') || str_starts_with(ltrim($raw), '<svg');
    }

    private static function isPng(UploadedFile $file, string $raw): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'png'
            || $file->getMimeType() === 'image/png'
            || str_starts_with($raw, "\x89PNG");
    }

    private static function extension(UploadedFile $file, string $bytes): string
    {
        return str_starts_with(ltrim($bytes), '<') || strtolower($file->getClientOriginalExtension()) === 'svg' ? 'svg' : 'png';
    }

    private static function contents(UploadedFile $file): string
    {
        if ($file instanceof TestingFile && is_resource($file->tempFile)) {
            rewind($file->tempFile);
            $contents = stream_get_contents($file->tempFile);

            return $contents === false ? '' : $contents;
        }

        $contents = file_get_contents($file->getPathname());

        return $contents === false ? '' : $contents;
    }

    private static function fileName(UploadedFile $file, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim($name) === '' ? 'logo.'.$extension : $name;

        return mb_substr($name, 0, 190);
    }
}
