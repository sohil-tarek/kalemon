<?php

namespace App\Support;

use App\Enums\FieldDataKind;
use App\Models\ExtractedWidget;
use App\Models\LessonElement;
use App\Models\MediaAsset;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * A .zip uploaded for a lesson element is unpacked into storage under a directory
 * named after the file. The folder name and path are stored on extracted_widgets,
 * one row per media file, not on lesson_elements.
 */
final class WidgetArchive
{
    private const MAX_FILES = 500;

    private const MAX_BYTES = 100 * 1024 * 1024;

    public static function sync(LessonElement $element): void
    {
        $element->loadMissing('contentType.fields');
        $found = self::zipMedia($element);

        if ($found === null) {
            return;
        }

        [$fieldKey, $media] = $found;

        if (ExtractedWidget::query()->where('media_asset_id', $media->id)->exists()) {
            return;
        }

        $placed = self::place($media, $fieldKey);

        ExtractedWidget::query()->create([
            'media_asset_id' => $media->id,
            'name' => $placed['name'],
            'path' => $placed['path'],
        ]);
    }

    public static function forElement(LessonElement $element): ?ExtractedWidget
    {
        $element->loadMissing('contentType.fields');
        $found = self::zipMedia($element);

        if ($found === null) {
            return null;
        }

        return ExtractedWidget::query()->where('media_asset_id', $found[1]->id)->first();
    }

    /**
     * Removes the unpacked folder when its media file is deleted.
     */
    public static function forgetMedia(MediaAsset $media): void
    {
        $widget = ExtractedWidget::query()->where('media_asset_id', $media->id)->first();

        if ($widget === null) {
            return;
        }

        $top = self::topDirectory($widget->path);
        $widget->delete();

        if ($top !== null && ! self::inUse($top)) {
            Storage::disk(self::disk())->deleteDirectory($top);
        }
    }

    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk(self::disk())->url($path.'/index.html');
    }

    /**
     * @return array{0: string, 1: MediaAsset}|null
     */
    private static function zipMedia(LessonElement $element): ?array
    {
        $data = $element->data ?? [];

        foreach ($element->contentType->fields as $field) {
            if ($field->data_kind !== FieldDataKind::ArchiveFile) {
                continue;
            }

            $value = $data[$field->field_key] ?? null;

            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                continue;
            }

            $media = MediaAsset::query()->find((int) $value);

            if ($media !== null && self::isZip($media)) {
                return [$field->field_key, $media];
            }
        }

        return null;
    }

    /**
     * @return array{name: string, path: string}
     */
    private static function place(MediaAsset $media, string $fieldKey): array
    {
        $name = self::directoryName($media->original_name);
        $top = 'widgets/'.$name;

        if (self::inUse($top)) {
            $top = 'widgets/'.$name.'-'.$media->id;
            $name = $name.'-'.$media->id;
        }

        $files = self::entries($media, $fieldKey);
        $index = self::indexEntry($files, $fieldKey);
        $disk = self::disk();

        Storage::disk($disk)->deleteDirectory($top);

        foreach ($files as $relative => $contents) {
            Storage::disk($disk)->put($top.'/'.$relative, $contents, ['visibility' => 'public']);
        }

        $folder = dirname($index);

        return [
            'name' => $name,
            'path' => $folder === '.' ? $top : $top.'/'.$folder,
        ];
    }

    /**
     * @return array<string, string> relative path => contents
     */
    private static function entries(MediaAsset $media, string $fieldKey): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'widget');

        if ($tmp === false) {
            throw ValidationException::withMessages([
                'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
            ]);
        }

        file_put_contents($tmp, Storage::disk($media->disk)->get((string) $media->path));

        $zip = new ZipArchive;
        $opened = $zip->open($tmp);

        if ($opened !== true) {
            @unlink($tmp);

            throw ValidationException::withMessages([
                'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
            ]);
        }

        $files = [];
        $bytes = 0;

        try {
            if ($zip->numFiles > self::MAX_FILES) {
                throw ValidationException::withMessages([
                    'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
                ]);
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $relative = self::relativeName($zip->getNameIndex($i), $fieldKey);

                if ($relative === null || self::isSymlink($zip, $i)) {
                    continue;
                }

                $contents = $zip->getFromIndex($i);

                if (! is_string($contents)) {
                    throw ValidationException::withMessages([
                        'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
                    ]);
                }

                $bytes += strlen($contents);

                if ($bytes > self::MAX_BYTES) {
                    throw ValidationException::withMessages([
                        'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
                    ]);
                }

                $files[$relative] = $contents;
            }
        } finally {
            $zip->close();
            @unlink($tmp);
        }

        return $files;
    }

    /**
     * @param  array<string, string>  $files
     */
    private static function indexEntry(array $files, string $fieldKey): string
    {
        $indexes = array_values(array_filter(
            array_keys($files),
            fn (string $path): bool => basename($path) === 'index.html',
        ));

        if ($indexes === []) {
            throw ValidationException::withMessages([
                'data.'.$fieldKey => __('elements.widget_needs_index', ['key' => $fieldKey]),
            ]);
        }

        usort($indexes, fn (string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/'));

        return $indexes[0];
    }

    private static function relativeName(string|false $name, string $fieldKey): ?string
    {
        if (! is_string($name) || $name === '') {
            return null;
        }

        $name = str_replace('\\', '/', $name);

        if (str_ends_with($name, '/')) {
            return null;
        }

        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            throw ValidationException::withMessages([
                'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
            ]);
        }

        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw ValidationException::withMessages([
                    'data.'.$fieldKey => __('elements.widget_invalid', ['key' => $fieldKey]),
                ]);
            }
        }

        return $name;
    }

    private static function isSymlink(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        $zip->getExternalAttributesIndex($index, $opsys, $attr);

        return (($attr >> 16) & 0170000) === 0120000;
    }

    private static function isZip(MediaAsset $media): bool
    {
        $name = strtolower($media->original_name ?: (string) $media->path);

        return str_ends_with($name, '.zip');
    }

    private static function directoryName(?string $original): string
    {
        $base = pathinfo($original ?: 'widget.zip', PATHINFO_FILENAME);
        $base = preg_replace('/[^\p{L}\p{N}_.-]+/u', '-', $base) ?? '';
        $base = trim((string) $base, '.-');

        return $base !== '' ? $base : 'widget';
    }

    private static function inUse(string $top): bool
    {
        return ExtractedWidget::query()
            ->where('path', $top)
            ->orWhere('path', 'like', $top.'/%')
            ->exists();
    }

    private static function topDirectory(?string $path): ?string
    {
        if ($path === null || $path === '' || ! str_starts_with($path, 'widgets/')) {
            return null;
        }

        $parts = explode('/', $path);

        return isset($parts[1]) && $parts[1] !== '' ? 'widgets/'.$parts[1] : null;
    }

    private static function disk(): string
    {
        return (string) config('kalemon.media.disk');
    }
}
