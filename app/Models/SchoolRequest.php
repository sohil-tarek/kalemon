<?php

namespace App\Models;

use App\Enums\SchoolRequestStatus;
use App\Enums\SchoolRequestType;
use Database\Factories\SchoolRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request a school sends to the platform (content report, seats, support).
 */
#[Fillable(['institution_id', 'submitted_by', 'type', 'title', 'details', 'related_lesson_uid', 'related_element_uid', 'requested_value', 'status', 'resolution_note', 'handled_by', 'handled_at'])]
class SchoolRequest extends Model
{
    /** @use HasFactory<SchoolRequestFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SchoolRequestType::class,
            'status' => SchoolRequestStatus::class,
            'requested_value' => 'array',
            'handled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
