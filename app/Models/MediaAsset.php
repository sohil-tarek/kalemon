<?php

namespace App\Models;

use App\Enums\ExternalProvider;
use App\Enums\MediaKind;
use Database\Factories\MediaAssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An uploaded file or an external (YouTube / Vimeo) video link.
 */
#[Fillable(['kind', 'disk', 'path', 'external_url', 'external_provider', 'mime_type', 'size_bytes', 'duration_seconds', 'original_name', 'uploaded_by'])]
class MediaAsset extends Model
{
    /** @use HasFactory<MediaAssetFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MediaKind::class,
            'external_provider' => ExternalProvider::class,
            'size_bytes' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return HasOne<ExtractedWidget, $this>
     */
    public function extractedWidget(): HasOne
    {
        return $this->hasOne(ExtractedWidget::class, 'media_asset_id');
    }
}
