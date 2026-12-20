<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Learners\ArchiveEnrollment;
use App\Actions\Learners\EnrollLearner;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Learners\EnrollLearnerRequest;
use App\Http\Resources\EnrollmentResource;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Learner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * A learner's course enrollments.
 */
class LearnerEnrollmentController extends Controller
{
    /**
     * Active and archived enrollments, the pinned course first, then newest; add ?include=course.
     */
    #[Authorize('view', 'learner')]
    public function index(Learner $learner): AnonymousResourceCollection
    {
        return EnrollmentResource::collection($learner->enrollments()->with('course')
            ->orderByDesc(Course::query()->select('is_pinned')->whereColumn('courses.id', 'enrollments.course_id'))
            ->latest('id')
            ->get());
    }

    /**
     * Enroll in a published course (or reactivate an archived enrollment).
     */
    #[Authorize('manageEnrollments', 'learner')]
    public function store(EnrollLearnerRequest $request, Learner $learner, EnrollLearner $enrollLearner): JsonResponse
    {
        $enrollment = $enrollLearner->handle($learner, Course::query()->findOrFail($request->integer('course_id')));

        return (new EnrollmentResource($enrollment->load('course')))->response()->setStatusCode(201);
    }

    /**
     * Take the learner out of the course. Progress is archived, not deleted.
     */
    #[Authorize('manageEnrollments', 'learner')]
    public function archive(Learner $learner, Enrollment $enrollment, ArchiveEnrollment $archiveEnrollment): EnrollmentResource
    {
        return new EnrollmentResource($archiveEnrollment->handle($enrollment->load(['course', 'learner'])));
    }
}
