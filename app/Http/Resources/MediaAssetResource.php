<?php

namespace App\Http\Resources;

use App\Actions\Media\ManageMedia;
use App\Enums\ExternalProvider;
use App\Models\MediaAsset;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin MediaAsset
 */
class MediaAssetResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $videoId = ManageMedia::videoId($this->external_provider, $this->external_url);

        return [
            'kind' => $this->kind->value,
            'kind_label' => $this->kind->label(),
            'url' => $this->external_url ?? ($this->path !== null ? Storage::disk($this->disk)->url($this->path) : null),
            'external_provider' => $this->external_provider?->value,
            'embed_url' => match (true) {
                $videoId === null => null,
                $this->external_provider === ExternalProvider::Youtube => "https://www.youtube-nocookie.com/embed/{$videoId}",
                default => "https://player.vimeo.com/video/{$videoId}",
            },
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'duration_seconds' => $this->duration_seconds,
            'original_name' => $this->original_name,
            'uploaded_by' => $this->uploaded_by,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
