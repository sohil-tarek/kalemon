<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Operations\HandleSchoolRequest;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Operations\ResolveSchoolRequestRequest;
use App\Http\Resources\SchoolRequestResource;
use App\Models\SchoolRequest;
use App\Policies\SchoolRequestPolicy;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * School requests (طلبات المدارس) as the platform sees them. Schools send them from the school portal.
 */
class SchoolRequestController extends Controller
{
    /**
     * Open first, then newest. Filters: filter[status], filter[type], filter[institution_id],
     * filter[search] (title or details). Central editors only see content reports.
     */
    #[Authorize('viewAny', SchoolRequest::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $types = array_map(fn ($type) => $type->value, SchoolRequestPolicy::visibleTypes($request->user()));

        $requests = QueryBuilder::for(SchoolRequest::query()->with(['institution:id,name', 'submitter:id,name'])->whereIn('type', $types)
            ->orderByRaw("case when status = 'open' then 0 else 1 end"))
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('type'),
                AllowedFilter::exact('institution_id'),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $q) => $q->whereLike('title', $term)->orWhereLike('details', $term));
                }),
            )
            ->allowedSorts('created_at')
            ->defaultSort('-created_at');

        return SchoolRequestResource::collection(JsonApiPagination::paginate($requests, $request));
    }

    #[Authorize('view', 'schoolRequest')]
    public function show(SchoolRequest $schoolRequest): SchoolRequestResource
    {
        return new SchoolRequestResource($schoolRequest);
    }

    /**
     * "نفّذ": mark done. A seats request also sets the school's seats (SEATS_BELOW_USAGE if too low).
     */
    #[Authorize('handle', 'schoolRequest')]
    public function complete(ResolveSchoolRequestRequest $request, SchoolRequest $schoolRequest, HandleSchoolRequest $handler): SchoolRequestResource
    {
        return new SchoolRequestResource($handler->complete($schoolRequest, $request->input('resolution_note')));
    }

    /**
     * "رفض بملاحظة": reject with a note.
     */
    #[Authorize('handle', 'schoolRequest')]
    public function reject(ResolveSchoolRequestRequest $request, SchoolRequest $schoolRequest, HandleSchoolRequest $handler): SchoolRequestResource
    {
        return new SchoolRequestResource($handler->reject($schoolRequest, $request->string('resolution_note')->toString()));
    }
}
