<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageStudents;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\StudentRequest;
use App\Http\Resources\Portal\StudentResource;
use App\Models\Learner;
use App\Queries\School\StudentQuery;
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
 * School portal · students page (/school/students), for the school picked by `portal.school`.
 */
class StudentController extends Controller
{
    public function __construct(private StudentQuery $students) {}

    /**
     * Read per call: the controller is built before the `portal.school` middleware runs.
     */
    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    /**
     * Filters: filter[search] (name, email or group name), filter[segment] (all, class, hybrid,
     * self, no_group, no_parent, never), filter[added] (any, week). Sorts: name, created_at
     * (default: newest first). Pages: page[number], page[size] (default 20).
     */
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        if ($request->boolean('minimal')) {
            return $this->minimal($request);
        }

        $query = QueryBuilder::for($this->students->base($this->context()->school()))
            ->allowedFilters(
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $this->students->search($query, is_array($value) ? implode(',', $value) : (string) $value)),
                AllowedFilter::callback('segment', fn (Builder $query, mixed $value) => $this->students->segment($query, (string) $value)),
                // From the reports page (a group's link): the students of one group.
                AllowedFilter::callback('group', fn (Builder $query, mixed $value) => $query->whereHas('groups', fn (Builder $g) => $g->whereKey((int) $value))),
                AllowedFilter::callback('added', function (Builder $query, mixed $value): void {
                    if ($value === 'week') {
                        $this->students->addedThisWeek($query);
                    }
                }),
            )
            ->allowedSorts(AllowedSort::field('name', 'learners.name'), AllowedSort::field('created_at', 'learners.created_at'))
            ->defaultSort('-created_at', '-id');

        return StudentResource::collection(JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE));
    }

    /**
     * `?minimal=1&course=<id>`: students for the group form's picker — name, email, their groups
     * and `current_group_in_course` (to warn «يُنقل من مجموعته»). filter[search] and pages work.
     */
    private function minimal(Request $request): JsonResponse
    {
        $course = $request->integer('course') ?: null;
        $query = Learner::query()
            ->where('institution_id', $this->context()->schoolId())
            ->with(['user:id,email', 'groups:id,name,course_id'])
            ->orderBy('learners.name');

        if (filled($request->input('filter.search'))) {
            $this->students->search($query, (string) $request->input('filter.search'));
        }

        $page = JsonApiPagination::paginate($query, $request, JsonApiPagination::SCHOOL_LIST_SIZE);

        return new JsonResponse([
            'data' => collect($page->items())->map(fn (Learner $s): array => [
                'type' => 'students',
                'id' => (string) $s->id,
                'attributes' => [
                    'full_name' => $s->name,
                    'email' => $s->user?->email,
                    'groups' => $s->groups->map(fn ($g): array => ['id' => $g->id, 'name' => $g->name, 'course_id' => $g->course_id])->values()->all(),
                    'current_group_in_course' => $course === null ? null : (fn ($g) => $g === null ? null : ['id' => $g->id, 'name' => $g->name])($s->groups->firstWhere('course_id', $course)),
                ],
            ])->all(),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function stats(): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'student-stats',
            'id' => (string) $this->context()->schoolId(),
            'attributes' => $this->students->stats($this->context()->school()),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(string $student): StudentResource
    {
        return new StudentResource($this->find($student));
    }

    public function store(StudentRequest $request, ManageStudents $students): JsonResponse
    {
        $learner = $students->create($this->context()->school(), $request->studentData());

        return (new StudentResource($this->find((string) $learner->id)))->response()->setStatusCode(201);
    }

    public function update(StudentRequest $request, string $student, ManageStudents $students): StudentResource
    {
        $students->update($this->find($student), $request->studentData(), $this->context()->school());

        return new StudentResource($this->find($student));
    }

    public function disable(string $student, ManageStudents $students): StudentResource
    {
        $students->disable($this->find($student), $this->context()->school());

        return new StudentResource($this->find($student));
    }

    public function enable(string $student, ManageStudents $students): StudentResource
    {
        $students->enable($this->find($student), $this->context()->school());

        return new StudentResource($this->find($student));
    }

    /**
     * Only a student who never logged in (otherwise 409 STUDENT_HAS_LOGGED_IN: disable instead).
     */
    public function destroy(string $student, ManageStudents $students): Response
    {
        $students->delete($this->find($student), $this->context()->school());

        return response()->noContent();
    }

    /**
     * A suggestion like Kalemon-8975 for the "add student" form.
     */
    public function generatePassword(): JsonResponse
    {
        return new JsonResponse(['meta' => ['password' => ManageStudents::generatePassword()]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function find(string $id): Learner
    {
        return $this->students->base($this->context()->school())->whereKey((int) $id)->firstOrFail();
    }
}
