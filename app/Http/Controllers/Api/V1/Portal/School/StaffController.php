<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageStaff;
use App\Actions\School\ManageStudents;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\StaffRequest;
use App\Http\Resources\Portal\StaffResource;
use App\Models\InstitutionMember;
use App\Queries\School\StaffQuery;
use App\Services\Portal\SchoolContext;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * School portal · staff page (/school/staff). Security-sensitive: see ManageStaff.
 */
class StaffController extends Controller
{
    public function __construct(private StaffQuery $staff) {}

    /**
     * Filters: filter[search] (name, email or role), filter[segment] (all, active, disabled,
     * never), filter[added] (any, week). Sorts: name, created_at, role (highest first).
     * Pages: page[number], page[size] (default 10).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = QueryBuilder::for($this->staff->base($this->context()->school()))
            ->allowedFilters(
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $this->staff->search($query, is_array($value) ? implode(',', $value) : (string) $value)),
                AllowedFilter::callback('segment', fn (Builder $query, mixed $value) => $this->staff->segment($query, (string) $value)),
                AllowedFilter::callback('added', function (Builder $query, mixed $value): void {
                    if ($value === 'week') {
                        $this->staff->addedThisWeek($query);
                    }
                }),
            )
            ->allowedSorts(
                AllowedSort::callback('name', fn (Builder $query, bool $descending) => $this->staff->sortByName($query, $descending)),
                AllowedSort::field('created_at', 'institution_members.created_at'),
                AllowedSort::callback('role', fn (Builder $query, bool $descending) => $this->staff->sortByRole($query, $descending)),
            )
            ->defaultSort('-created_at', '-id');

        return StaffResource::collection(JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE));
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'staff-stats',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => $this->staff->stats($this->context()->school()),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(string $staff): StaffResource
    {
        return new StaffResource($this->find($staff));
    }

    public function store(StaffRequest $request, ManageStaff $manage): JsonResponse
    {
        $member = $manage->create($this->context()->school(), $request->staffData(), $this->context()->member);

        return (new StaffResource($this->find((string) $member->id)))->response()->setStatusCode(201);
    }

    public function update(StaffRequest $request, string $staff, ManageStaff $manage): StaffResource
    {
        $manage->update($this->find($staff), $request->staffData(), $this->context()->member, $this->context()->school());

        return new StaffResource($this->find($staff));
    }

    public function disable(string $staff, ManageStaff $manage): StaffResource
    {
        $manage->disable($this->find($staff), $this->context()->member, $this->context()->school());

        return new StaffResource($this->find($staff));
    }

    public function enable(string $staff, ManageStaff $manage): StaffResource
    {
        $manage->enable($this->find($staff), $this->context()->member, $this->context()->school());

        return new StaffResource($this->find($staff));
    }

    public function destroy(string $staff, ManageStaff $manage): Response
    {
        $manage->delete($this->find($staff), $this->context()->member, $this->context()->school());

        return response()->noContent();
    }

    public function generatePassword(): JsonResponse
    {
        return new JsonResponse(['meta' => ['password' => ManageStudents::generatePassword()]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    private function find(string $id): InstitutionMember
    {
        return $this->staff->base($this->context()->school())->whereKey((int) $id)->firstOrFail();
    }
}
