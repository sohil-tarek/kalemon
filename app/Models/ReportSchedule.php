<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report emailed to school staff on a schedule, with a snapshot of the filters.
 */
#[Fillable(['institution_id', 'report_id', 'frequency', 'format', 'weekday', 'send_time', 'recipient_ids', 'filters', 'status', 'paused_reason', 'next_run_at', 'last_run_at', 'created_by'])]
class ReportSchedule extends Model
{
    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'recipient_ids' => 'array',
            'filters' => 'array',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Institution, $this>
     */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }
}
