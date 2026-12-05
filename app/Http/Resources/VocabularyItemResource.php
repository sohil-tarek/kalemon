<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\Preloaded;
use App\Http\Resources\Concerns\VersionedResource;
use App\Models\VocabularyItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A word on a division's vocabulary list (المفردات من قائمة المستوى).
 *
 * @mixin VocabularyItem
 */
class VocabularyItemResource extends JsonApiResource
{
    use VersionedResource;

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            ...$this->versionAttributes(),
            'division_uid' => fn (): string => Preloaded::get($this->resource, 'division_uid', fn () => $this->resource->loadMissing('division')->division->uid),
            'word' => $this->word,
            'word_vocalized' => $this->word_vocalized,
            'image_media_id' => $this->image_media_id,
            'audio_media_id' => $this->audio_media_id,
            'has_human_audio' => $this->has_human_audio,
        ];
    }
}
