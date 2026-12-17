<?php

namespace App\Actions\ContentTypes;

use App\Enums\AuditCategory;
use App\Enums\ProposalStatus;
use App\Models\ContentTypeProposal;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Proposals for new content types ("بطاقات تكرار"): an editor proposes, the owner approves
 * (which creates the type) or rejects with a note ("رفض بملاحظة").
 */
class ReviewProposal
{
    public function __construct(private ManageContentTypes $contentTypes) {}

    public function propose(string $name, ?string $description): ContentTypeProposal
    {
        return DB::transaction(function () use ($name, $description): ContentTypeProposal {
            $proposal = ContentTypeProposal::query()->create([
                'proposed_by' => request()->user()->getKey(),
                'name' => $name,
                'description' => $description,
                'status' => ProposalStatus::Pending,
            ]);

            Audit::record('content_type_proposal.created', AuditCategory::Content, $proposal, $name);

            return $proposal;
        });
    }

    /**
     * @param  array{name?: string, symbol: string, fields?: list<array<string, mixed>>, course_ids?: list<int>, review_note?: string|null}  $definition
     */
    public function approve(ContentTypeProposal $proposal, array $definition, ?UploadedFile $image = null): ContentTypeProposal
    {
        return DB::transaction(function () use ($proposal, $definition, $image): ContentTypeProposal {
            $type = $this->contentTypes->create([
                'name' => $definition['name'] ?? $proposal->name,
                'symbol' => $definition['symbol'],
                'fields' => $definition['fields'] ?? [],
                'course_ids' => $definition['course_ids'] ?? [],
            ], $image);

            $proposal->update([
                'status' => ProposalStatus::Approved,
                'review_note' => $definition['review_note'] ?? null,
                'reviewed_by' => request()->user()->getKey(),
                'reviewed_at' => now(),
                'content_type_id' => $type->id,
            ]);

            Audit::record('content_type_proposal.approved', AuditCategory::Content, $proposal, $proposal->name, ['content_type_id' => $type->id]);

            return $proposal;
        });
    }

    public function reject(ContentTypeProposal $proposal, string $note): ContentTypeProposal
    {
        return DB::transaction(function () use ($proposal, $note): ContentTypeProposal {
            $proposal->update([
                'status' => ProposalStatus::Rejected,
                'review_note' => $note,
                'reviewed_by' => request()->user()->getKey(),
                'reviewed_at' => now(),
            ]);

            Audit::record('content_type_proposal.rejected', AuditCategory::Content, $proposal, $proposal->name, ['note' => $note]);

            return $proposal;
        });
    }
}
