<?php

namespace App\Http\Resources;

use App\Models\ContentTypeProposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * Includable: proposer, reviewer, contentType.
 *
 * @mixin ContentTypeProposal
 */
class ContentTypeProposalResource extends JsonApiResource
{
    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'proposer' => UserResource::class,
        'reviewer' => UserResource::class,
        'contentType' => ContentTypeResource::class,
    ];

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'review_note' => $this->review_note,
            'proposed_by' => $this->proposed_by,
            'proposer_name' => fn (): ?string => $this->resource->loadMissing('proposer:id,name')->proposer?->name,
            'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at?->toIso8601ZuluString(),
            'content_type_id' => $this->content_type_id,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $viewer = $request->user();

        return $viewer === null ? [] : ['can' => ['review' => $viewer->can('review', $this->resource)]];
    }
}
