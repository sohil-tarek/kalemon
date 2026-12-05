<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Courses\CreateCourse;
use App\Actions\Courses\UpdateCourse;
use App\Actions\Courses\UpdateCourseVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Courses\StoreCourseRequest;
use App\Http\Requests\Platform\Courses\UpdateCourseRequest;
use App\Http\Requests\Platform\Courses\UpdateVisibilityRequest;
use App\Http\Resources\CourseResource;
use App\Models\Course;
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
 * Courses (الكورسات).
 */
class CourseController extends Controller
{
    /**
     * Filters: filter[status], filter[category], filter[division_type], filter[visible_to_all_schools],
     * filter[search] (name or code). Sorts: name, code, created_at.
     * Includes: brand, axes, versions, publishedVersion, draftVersion.
     */
    #[Authorize('viewAny', Course::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $courses = QueryBuilder::for(
            Course::query()->withCount(['institutions as enabled_institutions_count' => fn (Builder $query) => $query->where('institution_course.is_enabled', true)])
        )
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('category'),
                AllowedFilter::exact('division_type'),
                AllowedFilter::callback('visible_to_all_schools', fn (Builder $query, mixed $value) => $query->where('visible_to_all_schools', filter_var($value, FILTER_VALIDATE_BOOLEAN))),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner->whereLike('name', $term)->orWhereLike('code', $term));
                }),
            )
            ->allowedSorts('name', 'code', 'created_at')
            ->allowedIncludes('brand', 'axes', 'versions', 'publishedVersion', 'draftVersion')
            ->defaultSort('name');

        return CourseResource::collection(JsonApiPagination::paginate($courses, $request));
    }

    #[Authorize('view', 'course')]
    public function show(Course $course): CourseResource
    {
        return new CourseResource($course);
    }

    /**
     * Create a course (all 4 wizard steps in one request). It starts as draft 0.1, hidden from schools.
     */
    #[Authorize('create', Course::class)]
    public function store(StoreCourseRequest $request, CreateCourse $createCourse): JsonResponse
    {
        return (new CourseResource($createCourse->handle($request->wizardData())))->response()->setStatusCode(201);
    }

    /**
     * Check one wizard step (?step=1..4) without saving. 204 = valid.
     */
    #[Authorize('create', Course::class)]
    public function validateStep(StoreCourseRequest $request): Response
    {
        return response()->noContent();
    }

    #[Authorize('update', 'course')]
    public function update(UpdateCourseRequest $request, Course $course, UpdateCourse $updateCourse): CourseResource
    {
        return new CourseResource($updateCourse->handle($course, $request->changes(), $request->contentTypeIds()));
    }

    /**
     * Show or hide the course for all schools, and show or hide divisions for students (rule 9).
     */
    #[Authorize('changeVisibility', 'course')]
    public function visibility(UpdateVisibilityRequest $request, Course $course, UpdateCourseVisibility $updateVisibility): CourseResource
    {
        $visibleToAll = $request->has('visible_to_all_schools') ? $request->boolean('visible_to_all_schools') : null;

        return new CourseResource($updateVisibility->handle($course, $visibleToAll, $request->divisionVisibility()));
    }
}
