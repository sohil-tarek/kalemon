<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Badges\ManageBadges;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Badges\BadgeImageRequest;
use App\Http\Requests\Platform\Badges\BadgeRequest;
use App\Http\Requests\Platform\Badges\BadgeStatusRequest;
use App\Http\Resources\BadgeResource;
use App\Models\Badge;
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
 * The badge library (مكتبة الشارات).
 */
class BadgeController extends Controller
{
    /**
     * Filters: filter[status], filter[type], filter[visibility] (any of, comma separated),
     * filter[search] (Arabic/English name or message). Sorts: name_ar, created_at, updated_at,
     * awarded_count. Default: newest first.
     */
    #[Authorize('viewAny', Badge::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $badges = QueryBuilder::for(Badge::query()->withCount(['awards as awarded_count']))
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('type'),
                AllowedFilter::callback('visibility', function (Builder $query, mixed $value): void {
                    $query->where(function (Builder $inner) use ($value): void {
                        foreach ((array) $value as $place) {
                            $inner->orWhereJsonContains('visibility', (string) $place);
                        }
                    });
                }),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner
                        ->whereLike('name_ar', $term)
                        ->orWhereLike('name_en', $term)
                        ->orWhereLike('message_ar', $term));
                }),
            )
            ->allowedSorts('name_ar', 'created_at', 'updated_at', 'awarded_count')
            ->defaultSort('-created_at', '-id');

        return BadgeResource::collection(JsonApiPagination::paginate($badges, $request));
    }

    #[Authorize('view', 'badge')]
    public function show(Badge $badge): BadgeResource
    {
        return new BadgeResource($badge->loadCount(['awards as awarded_count']));
    }

    #[Authorize('create', Badge::class)]
    public function store(BadgeRequest $request, ManageBadges $badges): JsonResponse
    {
        return (new BadgeResource($badges->create($request->badgeData())))->response()->setStatusCode(201);
    }

    /**
     * Partial change. Status changes go to PATCH /badges/{badge}/status.
     */
    #[Authorize('update', 'badge')]
    public function update(BadgeRequest $request, Badge $badge, ManageBadges $badges): BadgeResource
    {
        return new BadgeResource($badges->update($badge, $request->badgeData()));
    }

    /**
     * Activating needs an image, both Arabic texts and a visibility (BADGE_NOT_READY).
     */
    #[Authorize('changeStatus', 'badge')]
    public function status(BadgeStatusRequest $request, Badge $badge, ManageBadges $badges): BadgeResource
    {
        return new BadgeResource($badges->changeStatus($badge, $request->status()));
    }

    /**
     * Only badges nobody earned (otherwise BADGE_HAS_AWARDS: disable it).
     */
    #[Authorize('delete', 'badge')]
    public function destroy(Badge $badge, ManageBadges $badges): Response
    {
        $badges->delete($badge);

        return response()->noContent();
    }

    #[Authorize('create', Badge::class)]
    public function uploadImage(BadgeImageRequest $request, ManageBadges $badges): JsonResponse
    {
        return response()->json(['data' => ['image_url' => $badges->storeImage($request->file('file'))]], 201);
    }
}
