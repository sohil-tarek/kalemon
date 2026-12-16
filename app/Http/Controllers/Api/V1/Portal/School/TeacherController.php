<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageTeachers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\TeacherRequest;
use App\Http\Resources\Portal\TeacherResource;
use App\Models\InstitutionMember;
use App\Queries\School\TeacherQuery;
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
 * School portal · teachers page (/school/teachers).
 */
class TeacherController extends Controller
{
    public function __construct(private TeacherQuery $teachers) {}

    /**
     * Filters: filter[search] (name or email), filter[segment] (all, no_groups, supervisors,
     * pending_grading), filter[added] (any, week). Sorts: name, created_at, pending_grading_count
     * (`-` = descending; default newest first). Pages: page[number], page[size] (default 20).
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        if ($request->boolean('minimal')) {
            return $this->minimal();
        }

        $query = QueryBuilder::for($this->teachers->base($this->context()->school()))
            ->allowedFilters(
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $this->teachers->search($query, is_array($value) ? implode(',', $value) : (string) $value)),
                AllowedFilter::callback('segment', fn (Builder $query, mixed $value) => $this->teachers->segment($query, (string) $value)),
                AllowedFilter::callback('added', function (Builder $query, mixed $value): void {
                    if ($value === 'week') {
                        $this->teachers->addedThisWeek($query);
                    }
                }),
            )
            ->allowedSorts(
                AllowedSort::callback('name', fn (Builder $query, bool $descending) => $this->teachers->sortByName($query, $descending)),
                AllowedSort::field('created_at', 'institution_members.created_at'),
                AllowedSort::field('pending_grading_count', 'institution_members.pending_grading_count'),
            )
            ->defaultSort('-created_at', '-id');

        return TeacherResource::collection(JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE));
    }

    /**
     * `?minimal=1`: every teacher of the school (with or without groups), names and ids only —
     * for the teacher filter and pickers on the groups page. Disabled teachers come last.
     */
    private function minimal(): JsonResponse
    {
        $teachers = $this->teachers->base($this->context()->school())->get()
            ->sortBy(fn (InstitutionMember $t): string => ($t->status->value === 'suspended' ? '1' : '0').$t->user?->name)
            ->values();

        return new JsonResponse(['data' => $teachers->map(fn (InstitutionMember $t): array => [
            'type' => 'teachers',
            'id' => (string) $t->id,
            'attributes' => [
                'full_name' => $t->user?->name,
                'status' => $t->status->value === 'suspended' ? 'disabled' : 'active',
                'last_login_at' => $t->user?->last_active_at?->toIso8601String(),
                'groups_count' => (int) $t->groups_count,
            ],
        ])->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'teacher-stats',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => $this->teachers->stats($this->context()->school()),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(string $teacher): TeacherResource
    {
        return new TeacherResource($this->find($teacher));
    }

    public function store(TeacherRequest $request, ManageTeachers $teachers): JsonResponse
    {
        $teacher = $teachers->create($this->context()->school(), $request->teacherData());

        return (new TeacherResource($this->find((string) $teacher->id)))->response()->setStatusCode(201);
    }

    public function update(TeacherRequest $request, string $teacher, ManageTeachers $teachers): TeacherResource
    {
        $teachers->update($this->find($teacher), $request->teacherData(), $this->context()->school());

        return new TeacherResource($this->find($teacher));
    }

    /**
     * 409 TEACHER_HAS_GROUPS (with `meta.groups`) while groups are assigned.
     */
    public function disable(string $teacher, ManageTeachers $teachers): TeacherResource
    {
        $teachers->disable($this->find($teacher), $this->context()->school());

        return new TeacherResource($this->find($teacher));
    }

    public function enable(string $teacher, ManageTeachers $teachers): TeacherResource
    {
        $teachers->enable($this->find($teacher), $this->context()->school());

        return new TeacherResource($this->find($teacher));
    }

    public function destroy(string $teacher, ManageTeachers $teachers): Response
    {
        $teachers->delete($this->find($teacher), $this->context()->school());

        return response()->noContent();
    }

    public function generatePassword(): JsonResponse
    {
        return new JsonResponse(['meta' => ['password' => ManageTeachers::generatePassword()]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    private function find(string $id): InstitutionMember
    {
        return $this->teachers->base($this->context()->school())->whereKey((int) $id)->firstOrFail();
    }
}
