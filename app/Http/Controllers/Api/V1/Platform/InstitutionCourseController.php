<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Institutions\DisableInstitutionCourse;
use App\Actions\Institutions\EnableInstitutionCourse;
use App\Http\Controllers\Controller;
use App\Http\Resources\CourseResource;
use App\Models\Course;
use App\Models\Institution;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Courses switched on or off for one institution.
 */
class InstitutionCourseController extends Controller
{
    /**
     * Every course ever switched on for the institution, with `meta.enablement`.
     */
    #[Authorize('view', 'institution')]
    public function index(Institution $institution): AnonymousResourceCollection
    {
        return CourseResource::collection($institution->courses()->orderBy('name')->get());
    }

    /**
     * Switch a course on. Only published courses; archived progress is restored.
     */
    #[Authorize('manageCourses', 'institution')]
    public function enable(Institution $institution, Course $course, EnableInstitutionCourse $enableCourse): CourseResource
    {
        $enableCourse->handle($institution, $course);

        return new CourseResource($institution->courses()->whereKey($course->id)->firstOrFail());
    }

    /**
     * Switch a course off. Students' progress is archived, never deleted.
     */
    #[Authorize('manageCourses', 'institution')]
    public function disable(Institution $institution, Course $course, DisableInstitutionCourse $disableCourse): CourseResource
    {
        $institution->courses()->whereKey($course->id)->firstOrFail();
        $disableCourse->handle($institution, $course);

        return new CourseResource($institution->courses()->whereKey($course->id)->firstOrFail());
    }
}
