<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageGroups;
use App\Enums\GroupDuration;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\GroupRequest;
use App\Http\Resources\Portal\GroupResource;
use App\Http\Resources\Portal\StudentResource;
use App\Models\LearnerGroup;
use App\Queries\School\GroupQuery;
use App\Queries\School\StudentQuery;
use App\Services\Portal\SchoolContext;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * School portal · groups page (/school/groups).
 */
class GroupController extends Controller
{
    public function __construct(private GroupQuery $groups) {}

    /**
     * Filters: filter[status] (all = not archived (default), active, needs_teacher, temporary,
     * archived), filter[course] (course id), filter[teacher] (none or a teacher id),
     * filter[mode] (class, self, hybrid), filter[search] (group, course or teacher name).
     * Sorts: name, students_count. Pages: page[number], page[size] (default 20).
     * `?for=student-assign`: every open group, no pages (for forms).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = QueryBuilder::for($this->groups->base($this->context()->school()))
            ->allowedFilters(
                AllowedFilter::callback('status', fn (Builder $q, mixed $v) => $this->groups->status($q, (string) $v))->default('all'),
                AllowedFilter::callback('course', fn (Builder $q, mixed $v) => $q->where('learner_groups.course_id', (int) $v)),
                AllowedFilter::callback('teacher', fn (Builder $q, mixed $v) => $this->groups->teacher($q, (string) $v)),
                AllowedFilter::callback('mode', fn (Builder $q, mixed $v) => $this->groups->mode($q, (string) $v)),
                AllowedFilter::callback('search', fn (Builder $q, mixed $v) => $this->groups->search($q, is_array($v) ? implode(',', $v) : (string) $v)),
            )
            ->allowedSorts(AllowedSort::field('name', 'learner_groups.name'), AllowedSort::field('students_count', 'learners_count'))
            ->defaultSort('name');

        if ($request->query('for') === 'student-assign') {
            return GroupResource::collection($query->get());
        }

        return GroupResource::collection(JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE));
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'group-stats',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => $this->groups->stats($this->context()->school()),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * The group with its students (for the side drawer).
     */
    public function show(string $group): JsonResponse
    {
        $found = $this->find($group);
        $students = $found->learners()->with('user:id,email')->orderBy('learners.name')->get(['learners.id', 'learners.name', 'learners.user_id']);

        return (new GroupResource($found))->additional(['meta' => [
            'students' => $students->map(fn ($s): array => ['id' => $s->id, 'full_name' => $s->name, 'email' => $s->user?->email])->all(),
        ]])->response();
    }

    /**
     * «عرض الطلاب»: the group's students, paged, as the students page shows them.
     */
    public function students(Request $request, string $group, StudentQuery $students): AnonymousResourceCollection
    {
        $found = $this->find($group);
        $query = $students->base($this->context()->school())
            ->whereHas('groups', fn (Builder $g) => $g->where('learner_groups.id', $found->id))
            ->orderBy('learners.name');

        return StudentResource::collection(JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE));
    }

    /**
     * Students already in another group of the same course are moved (`meta.moved`).
     */
    public function store(GroupRequest $request, ManageGroups $manage): JsonResponse
    {
        $result = $manage->create($this->context()->school(), $request->groupData());

        return $this->withSummary($result)->setStatusCode(201);
    }

    public function update(GroupRequest $request, string $group, ManageGroups $manage): JsonResponse
    {
        return $this->withSummary($manage->update($this->find($group), $request->groupData(), $this->context()->school()));
    }

    /**
     * Students leave the group («بلا مجموعة» in that course, progress kept).
     */
    public function archive(string $group, ManageGroups $manage): GroupResource
    {
        $manage->archive($this->find($group), $this->context()->school());

        return new GroupResource($this->find($group));
    }

    /**
     * Optional body for an expired temporary group: {duration_type, expires_at}.
     */
    public function unarchive(Request $request, string $group, ManageGroups $manage): GroupResource
    {
        $data = $request->validate([
            'duration_type' => ['sometimes', Rule::enum(GroupDuration::class)],
            'expires_at' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:today'],
        ]);
        if (isset($data['duration_type'])) {
            $data['duration_type'] = GroupDuration::from($data['duration_type']);
        }

        $manage->unarchive($this->find($group), $data, $this->context()->school());

        return new GroupResource($this->find($group));
    }

    /**
     * Students become «بلا مجموعة» in that course (progress kept). Ask for confirmation first.
     */
    public function destroy(string $group, ManageGroups $manage): Response
    {
        $manage->delete($this->find($group), $this->context()->school());

        return response()->noContent();
    }

    /**
     * @param  array{group: LearnerGroup, added: int, moved: list<array{student_id: int, from_group_id: int}>}  $result
     */
    private function withSummary(array $result): JsonResponse
    {
        return (new GroupResource($this->find((string) $result['group']->id)))
            ->additional(['meta' => ['added' => $result['added'], 'moved' => $result['moved']]])
            ->response();
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    private function find(string $id): LearnerGroup
    {
        return $this->groups->base($this->context()->school())->whereKey((int) $id)->firstOrFail();
    }
}
