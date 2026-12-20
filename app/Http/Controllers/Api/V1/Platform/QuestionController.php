<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Assessment\ManageQuestions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Assessment\QuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\Course;
use App\Models\Question;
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
 * The question bank of a course (بنك الأسئلة).
 */
class QuestionController extends Controller
{
    /**
     * Filters: filter[status], filter[type], filter[axis_id], filter[lesson_outcome_uid],
     * filter[unit_outcome_uid], filter[unused] (true = in no exam), filter[search] (prompt). Newest first.
     */
    #[Authorize('view', 'course')]
    public function index(Request $request, Course $course): AnonymousResourceCollection
    {
        $questions = QueryBuilder::for($course->questions()->with('options')->withCount('exams')->getQuery())
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('type'),
                AllowedFilter::exact('axis_id'),
                AllowedFilter::exact('lesson_outcome_uid'),
                AllowedFilter::exact('unit_outcome_uid'),
                AllowedFilter::callback('unused', fn (Builder $query, mixed $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? $query->doesntHave('exams') : $query->has('exams')),
                AllowedFilter::callback('search', fn (Builder $query, mixed $value) => $query->whereLike('prompt', '%'.(is_array($value) ? implode(',', $value) : $value).'%')),
            )
            ->allowedSorts('created_at')
            ->defaultSort('-created_at');

        return QuestionResource::collection(JsonApiPagination::paginate($questions, $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    #[Authorize('view', 'course')]
    public function show(Course $course, Question $question): QuestionResource
    {
        return new QuestionResource($question);
    }

    #[Authorize('update', 'course')]
    public function store(QuestionRequest $request, Course $course, ManageQuestions $questions): JsonResponse
    {
        return (new QuestionResource($questions->create($course, $request->validated())))->response()->setStatusCode(201);
    }

    /**
     * Edit a question. `options` replaces all options.
     */
    #[Authorize('update', 'course')]
    public function update(QuestionRequest $request, Course $course, Question $question, ManageQuestions $questions): QuestionResource
    {
        return new QuestionResource($questions->update($question, $request->validated()));
    }

    #[Authorize('update', 'course')]
    public function publish(Course $course, Question $question, ManageQuestions $questions): QuestionResource
    {
        return new QuestionResource($questions->publish($question));
    }

    #[Authorize('update', 'course')]
    public function archive(Course $course, Question $question, ManageQuestions $questions): QuestionResource
    {
        return new QuestionResource($questions->archive($question));
    }

    #[Authorize('update', 'course')]
    public function restore(Course $course, Question $question, ManageQuestions $questions): QuestionResource
    {
        return new QuestionResource($questions->restore($question));
    }

    /**
     * Delete a question that no exam uses and no learner answered (QUESTION_IN_USE otherwise).
     */
    #[Authorize('update', 'course')]
    public function destroy(Course $course, Question $question, ManageQuestions $questions): Response
    {
        $questions->delete($question);

        return response()->noContent();
    }
}
