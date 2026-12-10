<?php

namespace App\Support;

use App\Enums\AuditCategory;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes rows to the append-only audit log (docs/api-conventions.md §12).
 *
 * Call it from Actions, inside the same DB transaction as the change it records.
 */
class Audit
{
    /**
     * @param  string  $action  machine key in `entity.verb` past tense, e.g. `institution.created`
     * @param  array<string, mixed>  $metadata  before/after values, ticket numbers …
     * @param  int|null  $institutionId  the school the change belongs to (shown in that school's audit log)
     */
    public static function record(
        string $action,
        AuditCategory $category,
        ?Model $target = null,
        ?string $label = null,
        array $metadata = [],
        ?int $institutionId = null,
    ): AuditLog {
        $request = request();
        $actorId = $request->user()?->getKey();

        return AuditLog::query()->create([
            'occurred_at' => now(),
            'actor_id' => $actorId,
            'institution_id' => $institutionId,
            'action' => $action,
            'category' => $category,
            'school_category' => $institutionId === null ? null : SchoolAuditCategory::for($action, $actorId === null ? null : (int) $actorId),
            'target_type' => $target?->getMorphClass(),
            'target_id' => $target?->getKey(),
            'target_label' => $label,
            'metadata' => $metadata === [] ? null : $metadata,
            'ip_address' => $request->ip(),
        ]);
    }
}
