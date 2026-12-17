<?php

namespace App\Support;

use App\Models\ContentType;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Cover images for content types, levels, units, lessons and lesson elements.
 * The file lives on the media disk; the API returns its public URL.
 */
final class ContentImage
{
    public static function store(UploadedFile $file): string
    {
        return $file->store('content/'.now()->format('Y/m'), [
            'disk' => self::disk(),
            'visibility' => 'public',
        ]);
    }

    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk(self::disk())->url($path);
    }

    /**
     * Removes a file once no content row still points at it (a draft copy shares the path).
     */
    public static function forget(?string $path): void
    {
        if ($path === null || $path === '' || self::inUse($path)) {
            return;
        }

        Storage::disk(self::disk())->delete($path);
    }

    private static function inUse(string $path): bool
    {
        return ContentType::query()->where('image_path', $path)->exists()
            || Division::query()->where('image_path', $path)->exists()
            || Unit::query()->where('image_path', $path)->exists()
            || Lesson::query()->where('image_path', $path)->exists()
            || LessonElement::query()->where('image_path', $path)->exists();
    }

    private static function disk(): string
    {
        return (string) config('kalemon.media.disk');
    }
}
