<?php

namespace App\Actions\Media;

use App\Enums\AuditCategory;
use App\Enums\ExternalProvider;
use App\Enums\MediaKind;
use App\Exceptions\BusinessRuleException;
use App\Models\ExcelImport;
use App\Models\LessonElement;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\VocabularyItem;
use App\Services\Content\ElementDataRules;
use App\Support\Audit;
use App\Support\WidgetArchive;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores uploaded files and external video links in the media library.
 */
class ManageMedia
{
    public function upload(UploadedFile $file, MediaKind $kind): MediaAsset
    {
        $disk = config('kalemon.media.disk');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $path = $file->storeAs('media/'.$kind->value.'/'.now()->format('Y/m'), Str::uuid().'.'.$extension, ['disk' => $disk, 'visibility' => 'public']);

        return DB::transaction(function () use ($file, $kind, $disk, $path): MediaAsset {
            $media = MediaAsset::query()->create([
                'kind' => $kind,
                'disk' => $disk,
                'path' => $path,
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
                'uploaded_by' => request()->user()?->getKey(),
            ]);

            Audit::record('media.uploaded', AuditCategory::Content, $media, $media->original_name, ['kind' => $kind->value]);

            return $media;
        });
    }

    public function addExternalVideo(string $url, ?int $durationSeconds = null): MediaAsset
    {
        $provider = self::providerOf($url)
            ?? throw BusinessRuleException::make('UNSUPPORTED_VIDEO_URL', 422);

        return DB::transaction(function () use ($url, $provider, $durationSeconds): MediaAsset {
            $media = MediaAsset::query()->create([
                'kind' => MediaKind::Video,
                'external_url' => $url,
                'external_provider' => $provider,
                'duration_seconds' => $durationSeconds,
                'uploaded_by' => request()->user()?->getKey(),
            ]);

            Audit::record('media.video_linked', AuditCategory::Content, $media, $url, ['provider' => $provider->value]);

            return $media;
        });
    }

    /**
     * Deletes the record and its file, unless vocabulary, a question or an import still uses it.
     */
    public function delete(MediaAsset $media): void
    {
        if ($this->isInUse($media)) {
            throw BusinessRuleException::make('MEDIA_IN_USE');
        }

        DB::transaction(function () use ($media): void {
            Audit::record('media.deleted', AuditCategory::Content, null, $media->original_name ?? $media->external_url, ['kind' => $media->kind->value]);

            WidgetArchive::forgetMedia($media);

            if ($media->disk !== null && $media->path !== null) {
                Storage::disk($media->disk)->delete($media->path);
            }

            $media->delete();
        });
    }

    public function isInUse(MediaAsset $media): bool
    {
        return VocabularyItem::query()->where('image_media_id', $media->id)->orWhere('audio_media_id', $media->id)->exists()
            || Question::query()->where('prompt_audio_media_id', $media->id)->exists()
            || QuestionOption::query()->where('media_id', $media->id)->exists()
            || ExcelImport::query()->where('file_media_id', $media->id)->exists()
            || $this->usedInElementData($media);
    }

    /**
     * Files referenced from lesson elements' `data` (videos' transcripts, story pages, model audio…).
     */
    private function usedInElementData(MediaAsset $media): bool
    {
        foreach (LessonElement::query()->whereNotNull('data')->with('contentType.fields')->lazy(200) as $element) {
            if (in_array($media->id, ElementDataRules::mediaIds($element->contentType, $element->data), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * YouTube or Vimeo, from the URL's host; null for anything else.
     */
    public static function providerOf(string $url): ?ExternalProvider
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www\.|m\.)/', '', $host);

        return match ($host) {
            'youtube.com', 'youtu.be', 'youtube-nocookie.com' => ExternalProvider::Youtube,
            'vimeo.com', 'player.vimeo.com' => ExternalProvider::Vimeo,
            default => null,
        };
    }

    /**
     * The video id inside a YouTube / Vimeo URL, for building embed links.
     */
    public static function videoId(?ExternalProvider $provider, ?string $url): ?string
    {
        if ($provider === null || $url === null) {
            return null;
        }

        $patterns = match ($provider) {
            ExternalProvider::Youtube => ['~youtu\.be/([\w-]{6,})~', '~[?&]v=([\w-]{6,})~', '~/(?:embed|shorts|live)/([\w-]{6,})~'],
            ExternalProvider::Vimeo => ['~vimeo\.com/(?:video/)?(\d+)~'],
        };

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $match)) {
                return $match[1];
            }
        }

        return null;
    }
}
