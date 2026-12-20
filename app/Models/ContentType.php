<?php

namespace App\Models;

use App\Enums\ActiveStatus;
use Database\Factories\ContentTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of lesson element. Core types cannot be removed (rule 17).
 */
#[Fillable(['name', 'symbol', 'is_core', 'status', 'created_by', 'image_path'])]
class ContentType extends Model
{
    /** @use HasFactory<ContentTypeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_core' => 'boolean',
            'status' => ActiveStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<ContentTypeField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(ContentTypeField::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Course, $this>
     */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'content_type_course')->ordered();
    }

    /**
     * @return HasMany<LessonElement, $this>
     */
    public function elements(): HasMany
    {
        return $this->hasMany(LessonElement::class);
    }
}
