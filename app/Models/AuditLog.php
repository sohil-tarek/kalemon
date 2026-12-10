<?php

namespace App\Models;

use App\Enums\AuditCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Append-only audit trail (rule 19). Rows can be created, never updated or deleted.
 */
#[Table(timestamps: false)]
#[Fillable(['occurred_at', 'actor_id', 'institution_id', 'action', 'category', 'school_category', 'target_type', 'target_id', 'target_label', 'metadata', 'ip_address'])]
class AuditLog extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => AuditCategory::class,
            'metadata' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Audit log rows are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Audit log rows are immutable.');
        });
    }
}
