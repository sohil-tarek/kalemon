<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\ContentTypes\ReviewProposal;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ContentTypes\ContentTypeRequest;
use App\Http\Requests\Platform\ContentTypes\ProposalRequest;
use App\Http\Requests\Platform\ContentTypes\RejectProposalRequest;
use App\Http\Resources\ContentTypeProposalResource;
use App\Models\ContentTypeProposal;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Proposals for new content types (اقتراح نوع محتوى). The owner sees all; editors see their own.
 */
class ContentTypeProposalController extends Controller
{
    /**
     * Filters: filter[status]. Sorts: created_at (default newest first). Includes: proposer, reviewer, contentType.
     */
    #[Authorize('viewAny', ContentTypeProposal::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $proposals = QueryBuilder::for(
            ContentTypeProposal::query()->when(
                ! $user->hasPlatformRole(PlatformRole::Owner),
                fn (Builder $query) => $query->where('proposed_by', $user->id),
            )
        )
            ->allowedFilters(AllowedFilter::exact('status'))
            ->allowedSorts('created_at')
            ->allowedIncludes('proposer', 'reviewer', 'contentType')
            ->defaultSort('-created_at');

        return ContentTypeProposalResource::collection(JsonApiPagination::paginate($proposals, $request));
    }

    #[Authorize('view', 'proposal')]
    public function show(ContentTypeProposal $proposal): ContentTypeProposalResource
    {
        return new ContentTypeProposalResource($proposal);
    }

    #[Authorize('create', ContentTypeProposal::class)]
    public function store(ProposalRequest $request, ReviewProposal $review): JsonResponse
    {
        $proposal = $review->propose($request->string('name')->value(), $request->input('description'));

        return (new ContentTypeProposalResource($proposal))->response()->setStatusCode(201);
    }

    /**
     * Approve: creates the content type from the definition sent (symbol required).
     */
    #[Authorize('review', 'proposal')]
    public function approve(ContentTypeRequest $request, ContentTypeProposal $proposal, ReviewProposal $review): ContentTypeProposalResource
    {
        return new ContentTypeProposalResource($review->approve($proposal, $request->definition(), $request->cover()));
    }

    /**
     * Reject with a note ("رفض بملاحظة").
     */
    #[Authorize('review', 'proposal')]
    public function reject(RejectProposalRequest $request, ContentTypeProposal $proposal, ReviewProposal $review): ContentTypeProposalResource
    {
        return new ContentTypeProposalResource($review->reject($proposal, $request->string('review_note')->value()));
    }
}
