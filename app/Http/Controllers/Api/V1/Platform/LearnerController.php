<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Learners\ActivateLearner;
use App\Actions\Learners\CreateIndependentLearner;
use App\Actions\Learners\ExportLearnerData;
use App\Actions\Learners\ResendLearnerInvitation;
use App\Actions\Learners\SuspendLearner;
use App\Actions\Learners\UpdateLearner;
use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Learners\StoreLearnerRequest;
use App\Http\Requests\Platform\Learners\UpdateLearnerRequest;
use App\Http\Resources\LearnerResource;
use App\Models\Learner;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Independent learners (المتعلمون المستقلون): learners who signed up with the platform, not a school.
 */
class LearnerController extends Controller
{
    /**
     * Filters: filter[status], filter[country_code], filter[is_adult] (true/false), filter[course_id]
     * (actively enrolled), filter[search] (learner name, learner email or guardian email).
     * Sorts: name, created_at, last_active_at. Includes: guardian, user, country, enrollments, enrollments.course.
     */
    #[Authorize('viewAny', Learner::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $learners = QueryBuilder::for(
            Learner::query()
                ->whereNull('institution_id')
                ->with(['user', 'guardian'])
                ->withCount(['enrollments as active_enrollments_count' => fn (Builder $query) => $query->where('status', EnrollmentStatus::Active)])
        )
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('country_code'),
                AllowedFilter::callback('is_adult', fn (Builder $query, mixed $value) => $query->where('is_adult', filter_var($value, FILTER_VALIDATE_BOOLEAN))),
                AllowedFilter::callback('course_id', fn (Builder $query, mixed $value) => $query->whereHas(
                    'enrollments',
                    fn (Builder $enrollments) => $enrollments->whereIn('course_id', (array) $value)->where('status', EnrollmentStatus::Active),
                )),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner
                        ->whereLike('name', $term)
                        ->orWhereHas('user', fn (Builder $user) => $user->whereLike('email', $term))
                        ->orWhereHas('guardian', fn (Builder $guardian) => $guardian->whereLike('email', $term)));
                }),
            )
            ->allowedSorts('name', 'created_at', 'last_active_at')
            ->allowedIncludes('guardian', 'user', 'country', 'enrollments', 'enrollments.course')
            ->defaultSort('name');

        return LearnerResource::collection(JsonApiPagination::paginate($learners, $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    #[Authorize('view', 'learner')]
    public function show(Learner $learner): LearnerResource
    {
        return new LearnerResource($learner->load(['user', 'guardian']));
    }

    /**
     * Create a learner and enroll them. Adults get an invitation; a child's guardian is invited
     * unless they already have an active account.
     */
    #[Authorize('create', Learner::class)]
    public function store(StoreLearnerRequest $request, CreateIndependentLearner $createLearner): JsonResponse
    {
        $learner = $createLearner->handle($request->learnerData());

        return (new LearnerResource($learner->load(['user', 'guardian'])))->response()->setStatusCode(201);
    }

    #[Authorize('update', 'learner')]
    public function update(UpdateLearnerRequest $request, Learner $learner, UpdateLearner $updateLearner): LearnerResource
    {
        return new LearnerResource($updateLearner->handle($learner, $request->validated())->load(['user', 'guardian']));
    }

    #[Authorize('suspend', 'learner')]
    public function suspend(Learner $learner, SuspendLearner $suspendLearner): LearnerResource
    {
        return new LearnerResource($suspendLearner->handle($learner)->load(['user', 'guardian']));
    }

    #[Authorize('activate', 'learner')]
    public function activate(Learner $learner, ActivateLearner $activateLearner): LearnerResource
    {
        return new LearnerResource($activateLearner->handle($learner)->load(['user', 'guardian']));
    }

    /**
     * Resend the invitation (to the adult, or to the child's guardian).
     */
    #[Authorize('resendInvitation', 'learner')]
    public function resendInvitation(Learner $learner, ResendLearnerInvitation $resendInvitation): LearnerResource
    {
        $invitation = $resendInvitation->handle($learner);

        return (new LearnerResource($learner->load(['user', 'guardian'])))->additional(['meta' => [
            'invitation_expires_at' => $invitation->expires_at->toIso8601ZuluString(),
            'sent_to' => $invitation->email,
        ]]);
    }

    /**
     * Download everything stored about the learner (personal-data request). Logged as `access`.
     */
    #[Authorize('export', 'learner')]
    public function export(Learner $learner, ExportLearnerData $exportLearnerData): JsonResponse
    {
        $filename = 'learner-'.$learner->id.'-export-'.now()->format('Ymd-His').'.json';

        return response()->json($exportLearnerData->handle($learner), 200, [
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
