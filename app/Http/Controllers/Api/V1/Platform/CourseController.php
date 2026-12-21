<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Courses\ArchiveCourse;
use App\Actions\Courses\CreateCourse;
use App\Actions\Courses\DeleteCourse;
use App\Actions\Courses\PublishCourse;
use App\Actions\Courses\UpdateCourse;
use App\Actions\Courses\UpdateCourseVisibility;
use App\Enums\CourseStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Courses\StoreCourseRequest;
use App\Http\Requests\Platform\Courses\UpdateCourseRequest;
use App\Http\Requests\Platform\Courses\UpdateVisibilityRequest;
use App\Http\Requests\Platform\Courses\VersionActionRequest;
use App\Http\Resources\CourseResource;
use App\Http\Resources\CourseVersionResource;
use App\Models\Course;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Courses (الكورسات).
 */
class CourseController extends Controller
{
    private const INCLUDES = ['brand', 'axes', 'versions', 'publishedVersion', 'draftVersion'];

    /**
     * Filters: filter[status], filter[category], filter[division_type], filter[visible_to_all_schools],
     * filter[is_published] (true: published and online, false: never published or taken offline),
     * filter[search] (name or code). Optional `institution_id` (or `school_id`): only courses
     * switched on for that school. Sorts: name, code, created_at.
     * Pinned courses always come first; the sort applies within pinned and unpinned courses.
     * Includes: brand, axes, versions, publishedVersion, draftVersion.
     */
    #[Authorize('viewAny', Course::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $schoolId = $this->schoolId($request);

        $query = Course::query()
            ->pinnedFirst()
            ->withCount(['institutions as enabled_institutions_count' => fn (Builder $query) => $query->where('institution_course.is_enabled', true)])
            ->with('contentTypes:content_types.id');

        if ($schoolId !== null) {
            $query->whereHas('institutions', fn (Builder $institutions) => $institutions
                ->where('institutions.id', $schoolId)
                ->where('institution_course.is_enabled', true));
        }

        $courses = QueryBuilder::for($query)
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('category'),
                AllowedFilter::exact('division_type'),
                AllowedFilter::callback('visible_to_all_schools', fn (Builder $query, mixed $value) => $query->where('visible_to_all_schools', filter_var($value, FILTER_VALIDATE_BOOLEAN))),
                AllowedFilter::callback('is_published', fn (Builder $query, mixed $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)
                    ? $query->whereNotNull('published_version_id')->where('status', '!=', CourseStatus::UnderConstruction)
                    : $query->where(fn (Builder $inner) => $inner->whereNull('published_version_id')->orWhere('status', CourseStatus::UnderConstruction))),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner->whereLike('name', $term)->orWhereLike('code', $term));
                }),
            )
            ->allowedSorts('name', 'code', 'created_at')
            ->allowedIncludes(...self::INCLUDES)
            ->defaultSort('name');

        $page = JsonApiPagination::paginate($courses, $request);
        $this->prepareIncludes($page->getCollection());

        return CourseResource::collection($page);
    }

    #[Authorize('view', 'course')]
    public function show(Request $request, Course $course): CourseResource
    {
        $includes = array_intersect(explode(',', (string) $request->query('include', '')), self::INCLUDES);
        $course->loadMissing($includes);
        $this->prepareIncludes(new EloquentCollection([$course]));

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

    /**
     * Publish the course (نشر). A course taken offline goes back online; a course never published
     * publishes its draft (publish checks run first). Optional change_summary. Owner only.
     */
    #[Authorize('publish', 'course')]
    public function publish(VersionActionRequest $request, Course $course, PublishCourse $publishCourse): CourseResource
    {
        return new CourseResource($publishCourse->publish($course, $request->input('change_summary')));
    }

    /**
     * Unpublish (إلغاء النشر): take the course offline. Schools and learners that already have it
     * keep it; it cannot be switched on for new ones until published again. Owner only.
     */
    #[Authorize('publish', 'course')]
    public function unpublish(Course $course, PublishCourse $publishCourse): CourseResource
    {
        return new CourseResource($publishCourse->unpublish($course));
    }

    /**
     * Archive (أرشفة): the course and its content stay, read-only, and it cannot be switched on
     * for new schools. Owner only.
     */
    #[Authorize('archive', 'course')]
    public function archive(Course $course, ArchiveCourse $archive): CourseResource
    {
        return new CourseResource($archive->archive($course));
    }

    /**
     * Restore an archived course (back to available, or under construction if never published).
     */
    #[Authorize('archive', 'course')]
    public function restore(Course $course, ArchiveCourse $archive): CourseResource
    {
        return new CourseResource($archive->restore($course));
    }

    /**
     * Delete a course that was never published and is not used (COURSE_IN_USE otherwise; archive it instead).
     */
    #[Authorize('delete', 'course')]
    public function destroy(Course $course, DeleteCourse $delete): Response
    {
        $delete->handle($course);

        return response()->noContent();
    }

    /**
     * Optional school id. `institution_id` and `school_id` mean the same school.
     */
    private function schoolId(Request $request): ?int
    {
        if (! $request->filled('institution_id') && ! $request->filled('school_id')) {
            return null;
        }

        $validated = $request->validate([
            'institution_id' => ['sometimes', 'integer', 'exists:institutions,id'],
            'school_id' => ['sometimes', 'integer', 'exists:institutions,id'],
        ]);

        $institutionId = isset($validated['institution_id']) ? (int) $validated['institution_id'] : null;
        $schoolId = isset($validated['school_id']) ? (int) $validated['school_id'] : null;

        if ($institutionId !== null && $schoolId !== null && $institutionId !== $schoolId) {
            throw ValidationException::withMessages([
                'school_id' => __('validation.custom.school_id.same_institution'),
            ]);
        }

        return $institutionId ?? $schoolId;
    }

    /**
     * Included versions are told their course (their `meta.can` reads it), and the counts the
     * included versions and axes show are loaded for the whole page at once instead of per row.
     *
     * @param  EloquentCollection<int, Course>  $courses
     */
    private function prepareIncludes(EloquentCollection $courses): void
    {
        $versions = new EloquentCollection;
        $axes = new EloquentCollection;

        foreach ($courses as $course) {
            if ($course->relationLoaded('axes')) {
                $axes = $axes->merge($course->axes);
            }

            foreach (['versions', 'publishedVersion', 'draftVersion'] as $relation) {
                if (! $course->relationLoaded($relation)) {
                    continue;
                }

                foreach ($relation === 'versions' ? $course->versions : array_filter([$course->{$relation}]) as $version) {
                    CourseVersionResource::knownCourse($version, $course);
                    $versions->push($version);
                }
            }
        }

        $versions->loadCount(['divisions', 'units', 'lessons']);
        $axes->loadCount('unitOutcomes');
    }
}
