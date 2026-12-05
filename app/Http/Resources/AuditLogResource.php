<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Queries\AuditLogQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * One audit-log row with a readable sentence.
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'occurred_at' => $this->occurred_at?->toIso8601ZuluString(),
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'action' => $this->action,
            'sentence' => AuditLogQuery::sentence($this->resource),
            'actor_id' => $this->actor_id,
            'actor_name' => $this->actor?->name,
            'target_type' => AuditLogQuery::targetKind($this->target_type),
            'target_id' => $this->target_id,
            'target_label' => $this->target_label,
            'metadata' => $this->metadata,
            'ip_address' => $this->ip_address,
        ];
    }
}
