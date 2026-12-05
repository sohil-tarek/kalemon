<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Operations\ManageTickets;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Operations\TicketRequest;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use App\Support\JsonApiPagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Support tickets (تذاكر الدعم) and the ticket-based access to a learner's data (rule 18).
 */
class SupportTicketController extends Controller
{
    /**
     * Newest first. Filters: filter[status], filter[institution_id], filter[learner_id],
     * filter[assigned_to], filter[mine] (true = assigned to me), filter[ticket_no].
     */
    #[Authorize('viewAny', SupportTicket::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $tickets = QueryBuilder::for(SupportTicket::query()->with(['institution:id,name', 'learner:id,name', 'assignee:id,name']))
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('institution_id'),
                AllowedFilter::exact('learner_id'),
                AllowedFilter::exact('assigned_to'),
                AllowedFilter::exact('ticket_no'),
                AllowedFilter::callback('mine', fn ($query, mixed $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $query->where('assigned_to', $request->user()->id) : $query),
            )
            ->allowedSorts('opened_at', 'ticket_no')
            ->defaultSort('-opened_at');

        return SupportTicketResource::collection(JsonApiPagination::paginate($tickets, $request));
    }

    /**
     * Open a ticket. With learner_id, the assignee (default: you) may view that learner's data until it closes.
     */
    #[Authorize('create', SupportTicket::class)]
    public function store(TicketRequest $request, ManageTickets $tickets): JsonResponse
    {
        return (new SupportTicketResource($tickets->open($request->validated(), $request->user())))->response()->setStatusCode(201);
    }

    #[Authorize('view', 'ticket')]
    public function show(SupportTicket $ticket): SupportTicketResource
    {
        return new SupportTicketResource($ticket);
    }

    #[Authorize('update', 'ticket')]
    public function update(TicketRequest $request, SupportTicket $ticket, ManageTickets $tickets): SupportTicketResource
    {
        return new SupportTicketResource($tickets->update($ticket, $request->validated()));
    }

    #[Authorize('update', 'ticket')]
    public function close(Request $request, SupportTicket $ticket, ManageTickets $tickets): SupportTicketResource
    {
        $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        return new SupportTicketResource($tickets->close($ticket, $request->input('note')));
    }

    /**
     * The learner's data through this ticket: only the assignee, only while open (DATA_ACCESS_REQUIRES_TICKET).
     * Every call is written to the audit log in the "access" category.
     */
    #[Authorize('view', 'ticket')]
    public function learner(Request $request, SupportTicket $ticket, ManageTickets $tickets): JsonResponse
    {
        return new JsonResponse(['meta' => $tickets->learnerRecord($ticket, $request->user())], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
