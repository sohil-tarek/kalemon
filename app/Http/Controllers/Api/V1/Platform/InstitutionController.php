<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Institutions\ActivateInstitution;
use App\Actions\Institutions\CreateInstitution;
use App\Actions\Institutions\SuspendInstitution;
use App\Actions\Institutions\UpdateInstitution;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Institutions\StoreInstitutionRequest;
use App\Http\Requests\Platform\Institutions\SuspendInstitutionRequest;
use App\Http\Requests\Platform\Institutions\UpdateInstitutionRequest;
use App\Http\Resources\InstitutionResource;
use App\Models\Institution;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Institutions (المؤسسات): schools that buy seats and switch courses on.
 */
class InstitutionController extends Controller
{
    /**
     * Filters: filter[status], filter[country_code] (comma = OR), filter[search] (name).
     * Sorts: name, created_at, contract_end, student_seats. Includes: country, courses, admins, admins.user.
     */
    #[Authorize('viewAny', Institution::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $institutions = QueryBuilder::for(Institution::query()->withUsage())
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('country_code'),
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $query->whereLike(
                    'name', '%'.(is_array($value) ? implode(',', $value) : $value).'%'
                )),
            )
            ->allowedSorts('name', 'created_at', 'contract_end', 'student_seats')
            ->allowedIncludes('country', 'courses', 'admins', 'admins.user')
            ->defaultSort('name');

        return InstitutionResource::collection(JsonApiPagination::paginate($institutions, $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    #[Authorize('view', 'institution')]
    public function show(Institution $institution): InstitutionResource
    {
        return new InstitutionResource($institution->loadCount('groups'));
    }

    /**
     * Create an institution (all 5 wizard steps in one request).
     */
    #[Authorize('create', Institution::class)]
    public function store(StoreInstitutionRequest $request, CreateInstitution $createInstitution): JsonResponse
    {
        $institution = $createInstitution->handle($request->wizardData());

        return (new InstitutionResource($institution))->response()->setStatusCode(201);
    }

    /**
     * Check one wizard step (?step=1..5) without saving. 204 = valid, 422 = errors.
     */
    #[Authorize('create', Institution::class)]
    public function validateStep(StoreInstitutionRequest $request): Response
    {
        return response()->noContent();
    }

    #[Authorize('update', 'institution')]
    public function update(UpdateInstitutionRequest $request, Institution $institution, UpdateInstitution $updateInstitution): InstitutionResource
    {
        return new InstitutionResource($updateInstitution->handle($institution, $request->validated()));
    }

    #[Authorize('suspend', 'institution')]
    public function suspend(SuspendInstitutionRequest $request, Institution $institution, SuspendInstitution $suspendInstitution): InstitutionResource
    {
        return new InstitutionResource($suspendInstitution->handle($institution, $request->input('reason')));
    }

    #[Authorize('activate', 'institution')]
    public function activate(Institution $institution, ActivateInstitution $activateInstitution): InstitutionResource
    {
        return new InstitutionResource($activateInstitution->handle($institution));
    }
}
