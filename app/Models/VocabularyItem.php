<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Models\Concerns\Versioned;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A word on a division's vocabulary list.
 */
#[Fillable(['course_version_id', 'uid', 'status', 'division_id', 'word', 'word_vocalized', 'image_media_id', 'audio_media_id', 'has_human_audio'])]
class VocabularyItem extends Model
{
    use Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'has_human_audio' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Division, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function image(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'image_media_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function audio(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'audio_media_id');
    }

    /**
     * @return BelongsToMany<LessonElement, $this>
     */
    public function elements(): BelongsToMany
    {
        return $this->belongsToMany(LessonElement::class, 'element_vocabulary');
    }
}
