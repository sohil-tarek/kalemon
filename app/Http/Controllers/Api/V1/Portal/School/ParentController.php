<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageParents;
use App\Actions\School\ManageStudents;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\ParentRequest;
use App\Http\Resources\Portal\ParentResource;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Queries\School\ParentQuery;
use App\Services\Portal\LinkCodes;
use App\Services\Portal\ParentStatus;
use App\Services\Portal\SchoolContext;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * School portal · parents page (/school/parents). `{parent}` is the id of the guardian's row on
 * this school's list.
 */
class ParentController extends Controller
{
    public function __construct(private ParentQuery $parents) {}

    /**
     * Filters: filter[search] (guardian name / email or a child's name), filter[segment] (all,
     * linked, pending_email, invite_sent, disabled), filter[added] (any, week). Sorts: name,
     * created_at, child_name (first child alphabetically). Pages: page[number], page[size] (default 10).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $school = $this->context()->school();
        $query = QueryBuilder::for($this->parents->base($school))
            ->allowedFilters(
                AllowedFilter::callback('search', fn (Builder $q, mixed $v) => $this->parents->search($q, is_array($v) ? implode(',', $v) : (string) $v, $school)),
                AllowedFilter::callback('segment', fn (Builder $q, mixed $v) => ParentStatus::scope($q, (string) $v)),
                AllowedFilter::callback('added', function (Builder $q, mixed $v): void {
                    if ($v === 'week') {
                        $q->where('institution_guardians.created_at', '>=', now()->subDays(7));
                    }
                }),
            )
            ->allowedSorts(
                AllowedSort::field('name', 'users.name'),
                AllowedSort::field('created_at', 'institution_guardians.created_at'),
                AllowedSort::callback('child_name', fn (Builder $q, bool $desc) => $this->parents->sortByChild($q, $desc, $school)),
            )
            ->defaultSort('-created_at', '-id');

        $page = JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE);
        $this->loadChildren($request, collect($page->items()));

        return ParentResource::collection($page);
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'parent-stats',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => $this->parents->stats($this->context()->school()),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(Request $request, string $parent): ParentResource
    {
        return $this->resource($request, $this->find($parent));
    }

    /**
     * The guardian's children in this school (for «عرض الطلاب»).
     */
    public function children(Request $request, string $parent): JsonResponse
    {
        $row = $this->find($parent);
        $this->loadChildren($request, collect([$row]));

        return new JsonResponse(['data' => array_map(fn (array $child): array => [
            'type' => 'children',
            'id' => (string) $child['student_id'],
            'attributes' => $child,
        ], request()->attributes->get('parent_children')[$row->guardian_id] ?? [])], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function store(ParentRequest $request, ManageParents $manage): JsonResponse
    {
        $row = $manage->create($this->context()->school(), $request->parentData());

        return $this->resource($request, $this->find((string) $row->id))->response()->setStatusCode(201);
    }

    public function update(ParentRequest $request, string $parent, ManageParents $manage): ParentResource
    {
        $manage->update($this->find($parent), $request->parentData(), $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    /**
     * { student_id } — another child (or the same child's second guardian, e.g. father and mother).
     */
    public function link(Request $request, string $parent, ManageParents $manage): ParentResource
    {
        $request->validate(['student_id' => ['required', 'integer', Rule::exists('learners', 'id')->where('institution_id', $this->context()->schoolId())]], [], __('school.parent_attributes'));

        $manage->linkLearner($this->find($parent), Learner::query()->findOrFail($request->integer('student_id')), $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    public function unlink(Request $request, string $parent, string $student, ManageParents $manage): ParentResource
    {
        $learner = Learner::query()->where('institution_id', $this->context()->schoolId())->findOrFail((int) $student);
        $manage->unlinkLearner($this->find($parent), $learner, $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    public function resendInvite(Request $request, string $parent, ManageParents $manage): ParentResource
    {
        $manage->resendInvite($this->find($parent), $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    public function revokeInvite(string $parent, ManageParents $manage): Response
    {
        $manage->revokeInvite($this->find($parent), $this->context()->school());

        return response()->noContent();
    }

    public function disable(Request $request, string $parent, ManageParents $manage): ParentResource
    {
        $manage->disable($this->find($parent), $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    public function enable(Request $request, string $parent, ManageParents $manage): ParentResource
    {
        $manage->enable($this->find($parent), $this->context()->school());

        return $this->resource($request, $this->find($parent));
    }

    public function destroy(string $parent, ManageParents $manage): Response
    {
        $manage->delete($this->find($parent), $this->context()->school());

        return response()->noContent();
    }

    public function generatePassword(): JsonResponse
    {
        return new JsonResponse(['meta' => ['password' => ManageStudents::generatePassword()]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * A one-time code for this student's family (14 days). Shown once; a new one replaces it.
     */
    public function linkCode(string $student, LinkCodes $codes): JsonResponse
    {
        $learner = Learner::query()->where('institution_id', $this->context()->schoolId())->findOrFail((int) $student);

        return new JsonResponse(['meta' => $codes->generate($learner, $this->context()->school())], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  Collection<int, InstitutionGuardian>  $rows
     */
    public function loadChildren(Request $request, Collection $rows): void
    {
        // On the app's request (a FormRequest has its own copy of the attributes bag).
        request()->attributes->set('parent_children', $this->parents->children($this->context()->school(), $rows->pluck('guardian_id')->all()));
    }

    private function resource(Request $request, InstitutionGuardian $row): ParentResource
    {
        $this->loadChildren($request, collect([$row]));

        return new ParentResource($row);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    private function find(string $id): InstitutionGuardian
    {
        return $this->parents->base($this->context()->school())->whereKey((int) $id)->firstOrFail();
    }
}
