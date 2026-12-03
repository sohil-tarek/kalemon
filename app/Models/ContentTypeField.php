<?php

namespace App\Models;

use App\Enums\FieldDataKind;
use Database\Factories\ContentTypeFieldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A field definition of a content type (rule 8).
 */
#[Fillable(['content_type_id', 'field_key', 'name', 'data_kind', 'is_required', 'sort_order'])]
class ContentTypeField extends Model
{
    /** @use HasFactory<ContentTypeFieldFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data_kind' => FieldDataKind::class,
            'is_required' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ContentType, $this>
     */
    public function contentType(): BelongsTo
    {
        return $this->belongsTo(ContentType::class);
    }
}
