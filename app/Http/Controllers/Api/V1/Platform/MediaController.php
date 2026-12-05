<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Media\ManageMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Media\LinkVideoRequest;
use App\Http\Requests\Platform\Media\UploadMediaRequest;
use App\Http\Resources\MediaAssetResource;
use App\Models\MediaAsset;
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
 * Media library (مكتبة الوسائط): uploads and external videos, used by vocabulary, elements and questions.
 */
class MediaController extends Controller
{
    /**
     * Filters: filter[kind], filter[uploaded_by], filter[search] (file name or URL). Newest first.
     */
    #[Authorize('viewAny', MediaAsset::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $media = QueryBuilder::for(MediaAsset::query())
            ->allowedFilters(
                AllowedFilter::exact('kind'),
                AllowedFilter::exact('uploaded_by'),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner->whereLike('original_name', $term)->orWhereLike('external_url', $term));
                }),
            )
            ->allowedSorts('created_at', 'size_bytes')
            ->defaultSort('-created_at');

        return MediaAssetResource::collection(JsonApiPagination::paginate($media, $request));
    }

    #[Authorize('view', 'media')]
    public function show(MediaAsset $media): MediaAssetResource
    {
        return new MediaAssetResource($media);
    }

    /**
     * Upload a file (multipart/form-data: `file`, `kind`).
     */
    #[Authorize('create', MediaAsset::class)]
    public function store(UploadMediaRequest $request, ManageMedia $manageMedia): JsonResponse
    {
        return (new MediaAssetResource($manageMedia->upload($request->file('file'), $request->kind())))->response()->setStatusCode(201);
    }

    /**
     * Add a YouTube or Vimeo video by URL.
     */
    #[Authorize('create', MediaAsset::class)]
    public function linkVideo(LinkVideoRequest $request, ManageMedia $manageMedia): JsonResponse
    {
        $media = $manageMedia->addExternalVideo($request->string('url')->value(), $request->filled('duration_seconds') ? $request->integer('duration_seconds') : null);

        return (new MediaAssetResource($media))->response()->setStatusCode(201);
    }

    /**
     * Delete a file nobody uses (MEDIA_IN_USE otherwise).
     */
    #[Authorize('delete', 'media')]
    public function destroy(MediaAsset $media, ManageMedia $manageMedia): Response
    {
        $manageMedia->delete($media);

        return response()->noContent();
    }
}
