<?php

namespace App\Http\Resources;

use App\Models\SchoolRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * A school request with its school and sender.
 *
 * @mixin SchoolRequest
 */
class SchoolRequestResource extends JsonApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'institution_id' => $this->institution_id,
            'institution_name' => fn (): ?string => $this->resource->loadMissing('institution:id,name')->institution?->name,
            'submitted_by' => $this->submitted_by,
            'submitted_by_name' => fn (): ?string => $this->resource->loadMissing('submitter:id,name')->submitter?->name,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'title' => $this->title,
            'details' => $this->details,
            'related_lesson_uid' => $this->related_lesson_uid,
            'related_element_uid' => $this->related_element_uid,
            'requested_value' => $this->requested_value,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'resolution_note' => $this->resolution_note,
            'handled_by' => $this->handled_by,
            'handled_at' => $this->handled_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
