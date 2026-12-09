<?php

namespace App\Models;

use App\Enums\BadgeStatus;
use App\Enums\BadgeType;
use Database\Factories\BadgeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A badge of the badge library (مكتبة الشارات). Deleted badges are soft-deleted.
 */
#[Fillable(['name_ar', 'name_en', 'message_ar', 'message_en', 'image_url', 'type', 'visibility', 'status', 'created_by'])]
class Badge extends Model
{
    /** @use HasFactory<BadgeFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Fields a badge needs before it can be active.
     */
    public const REQUIRED_TO_ACTIVATE = ['name_ar', 'message_ar', 'image_url', 'visibility'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => BadgeType::class,
            'status' => BadgeStatus::class,
            'visibility' => 'array',
        ];
    }

    /**
     * @return HasMany<BadgeAward, $this>
     */
    public function awards(): HasMany
    {
        return $this->hasMany(BadgeAward::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Only active badges may be awarded. Disabling stops new awards; earned ones stay.
     */
    public function canBeAwarded(): bool
    {
        return $this->status === BadgeStatus::Active && ! $this->trashed();
    }

    /**
     * The fields still empty that activation needs.
     *
     * @return list<string>
     */
    public function missingForActivation(): array
    {
        return array_values(array_filter(
            self::REQUIRED_TO_ACTIVATE,
            fn (string $field): bool => blank($this->getAttribute($field)),
        ));
    }
}
