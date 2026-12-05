<?php

namespace App\Http\Resources;

use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A support ticket. `grants_data_access` is true while it is open and names a learner.
 *
 * @mixin SupportTicket
 */
class SupportTicketResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'ticket_no' => $this->ticket_no,
            'institution_id' => $this->institution_id,
            'institution_name' => fn (): ?string => $this->resource->loadMissing('institution:id,name')->institution?->name,
            'learner_id' => $this->learner_id,
            'learner_name' => fn (): ?string => $this->resource->loadMissing('learner:id,name')->learner?->name,
            'school_request_id' => $this->school_request_id,
            'opened_by' => $this->opened_by,
            'assigned_to' => $this->assigned_to,
            'assigned_to_name' => fn (): ?string => $this->resource->loadMissing('assignee:id,name')->assignee?->name,
            'reason' => $this->reason,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'grants_data_access' => $this->status->value === 'open' && $this->learner_id !== null,
            'opened_at' => $this->opened_at?->toIso8601ZuluString(),
            'closed_at' => $this->closed_at?->toIso8601ZuluString(),
        ];
    }
}
