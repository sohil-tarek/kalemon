<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Assessment\ManageExams;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Assessment\ExamRequest;
use App\Http\Resources\ExamResource;
use App\Models\Course;
use App\Models\Exam;
use App\Services\Assessment\ExamReadiness;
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
 * Exams of a course (الاختبارات).
 */
class ExamController extends Controller
{
    /**
     * Filters: filter[status], filter[scope], filter[selection_method], filter[unit_uid],
     * filter[lesson_uid], filter[search] (title). Newest first.
     */
    #[Authorize('view', 'course')]
    public function index(Request $request, Course $course): AnonymousResourceCollection
    {
        $exams = QueryBuilder::for($course->exams()->getQuery())
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('scope'),
                AllowedFilter::exact('selection_method'),
                AllowedFilter::exact('unit_uid'),
                AllowedFilter::exact('lesson_uid'),
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $query->whereLike('title', '%'.(is_array($value) ? implode(',', $value) : $value).'%')),
            )
            ->allowedSorts('created_at', 'title')
            ->defaultSort('-created_at');

        return ExamResource::collection(JsonApiPagination::paginate($exams, $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    #[Authorize('view', 'course')]
    public function show(Course $course, Exam $exam): ExamResource
    {
        return new ExamResource($exam);
    }

    #[Authorize('update', 'course')]
    public function store(ExamRequest $request, Course $course, ManageExams $exams): JsonResponse
    {
        return (new ExamResource($exams->create($course, $request->examData())))->response()->setStatusCode(201);
    }

    /**
     * Edit an exam. Scope, method and selection can only change while it is a draft.
     */
    #[Authorize('update', 'course')]
    public function update(ExamRequest $request, Course $course, Exam $exam, ManageExams $exams): ExamResource
    {
        return new ExamResource($exams->update($exam, $request->examData()));
    }

    #[Authorize('update', 'course')]
    public function duplicate(Course $course, Exam $exam, ManageExams $exams): JsonResponse
    {
        return (new ExamResource($exams->duplicate($exam)))->response()->setStatusCode(201);
    }

    /**
     * Bank readiness (جاهزية البنك): per outcome, needed = quota × max_attempts vs published questions.
     */
    #[Authorize('view', 'course')]
    public function readiness(Course $course, Exam $exam, ExamReadiness $readiness): JsonResponse
    {
        return new JsonResponse(['meta' => $readiness->check($exam)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Publish once the bank is ready (BANK_NOT_READY otherwise, details in meta.readiness).
     */
    #[Authorize('update', 'course')]
    public function publish(Course $course, Exam $exam, ManageExams $exams): ExamResource
    {
        return new ExamResource($exams->publish($exam));
    }

    /**
     * Published → draft, so the exam can be edited fully again (EXAM_IN_USE once learners attempted it).
     */
    #[Authorize('update', 'course')]
    public function unpublish(Course $course, Exam $exam, ManageExams $exams): ExamResource
    {
        return new ExamResource($exams->unpublish($exam));
    }

    #[Authorize('update', 'course')]
    public function archive(Course $course, Exam $exam, ManageExams $exams): ExamResource
    {
        return new ExamResource($exams->archive($exam));
    }

    #[Authorize('update', 'course')]
    public function destroy(Course $course, Exam $exam, ManageExams $exams): Response
    {
        $exams->delete($exam);

        return response()->noContent();
    }
}
