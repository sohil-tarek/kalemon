<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\ContentTypes\ManageContentTypes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\ContentTypes\ContentTypeRequest;
use App\Http\Resources\ContentTypeResource;
use App\Models\ContentType;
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
 * Content types (أنواع المحتوى) and their fields.
 */
class ContentTypeController extends Controller
{
    /**
     * Filters: filter[status], filter[is_core] (true/false), filter[course_id] (available in that
     * course), filter[search] (name or symbol). Sorts: name, created_at. Default: core first, then name.
     */
    #[Authorize('viewAny', ContentType::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $types = QueryBuilder::for(ContentType::query()->with(['fields', 'courses:id'])->withCount('elements'))
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::callback('is_core', fn (Builder $query, mixed $value) => $query->where('is_core', filter_var($value, FILTER_VALIDATE_BOOLEAN))),
                AllowedFilter::callback('course_id', fn (Builder $query, mixed $value) => $query->whereHas('courses', fn (Builder $courses) => $courses->whereIn('courses.id', (array) $value))),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner->whereLike('name', $term)->orWhereLike('symbol', $term));
                }),
            )
            ->allowedSorts('name', 'created_at')
            ->defaultSort('-is_core', 'name');

        return ContentTypeResource::collection(JsonApiPagination::paginate($types, $request));
    }

    #[Authorize('view', 'contentType')]
    public function show(ContentType $contentType): ContentTypeResource
    {
        return new ContentTypeResource($contentType->loadCount('elements'));
    }

    /**
     * Add a custom content type with its fields (owner only).
     */
    #[Authorize('create', ContentType::class)]
    public function store(ContentTypeRequest $request, ManageContentTypes $contentTypes): JsonResponse
    {
        return (new ContentTypeResource($contentTypes->create($request->definition(), $request->cover())))->response()->setStatusCode(201);
    }

    /**
     * Change a type. `fields` replaces the whole field list. Core types: `course_ids` and `image`.
     */
    #[Authorize('update', 'contentType')]
    public function update(ContentTypeRequest $request, ContentType $contentType, ManageContentTypes $contentTypes): ContentTypeResource
    {
        return new ContentTypeResource($contentTypes->update($contentType, $request->definition(), $request->cover()));
    }

    #[Authorize('archive', 'contentType')]
    public function archive(ContentType $contentType, ManageContentTypes $contentTypes): ContentTypeResource
    {
        return new ContentTypeResource($contentTypes->archive($contentType));
    }

    #[Authorize('restore', 'contentType')]
    public function restore(ContentType $contentType, ManageContentTypes $contentTypes): ContentTypeResource
    {
        return new ContentTypeResource($contentTypes->restore($contentType));
    }

    /**
     * Delete a custom type that no element uses (otherwise CONTENT_TYPE_IN_USE: archive it).
     */
    #[Authorize('delete', 'contentType')]
    public function destroy(ContentType $contentType, ManageContentTypes $contentTypes): Response
    {
        $contentTypes->delete($contentType);

        return response()->noContent();
    }
}
