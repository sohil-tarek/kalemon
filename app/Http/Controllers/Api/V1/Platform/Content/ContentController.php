<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Content\ReorderRequest;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Services\Content\ContentEditor;
use App\Services\Content\ContentPreloader;
use App\Support\ContentImage;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Shared endpoints of every content-tree type: list, show, archive, restore, delete, reorder.
 * Writes go through ContentEditor, which enforces the draft-only and delete-vs-archive rules.
 */
abstract class ContentController extends Controller
{
    public function __construct(protected ContentEditor $editor) {}

    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    /**
     * @return class-string<JsonApiResource>
     */
    abstract protected function resource(): string;

    /**
     * The route parameter that holds the row, e.g. "unit".
     */
    abstract protected function parameter(): string;

    /**
     * Parent filter for lists and reorder: [filter name, parent table, foreign key], or null.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    protected function parent(): ?array
    {
        return null;
    }

    /**
     * @return list<string>
     */
    protected function includes(): array
    {
        return [];
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected function scopeList(Builder $query): void {}

    /**
     * Default page size of the list when the client sends no page[size].
     */
    protected function pageSize(): int
    {
        return JsonApiPagination::DEFAULT_SIZE;
    }

    /**
     * Stores the optional cover and returns the column to save.
     *
     * @return array{image_path?: string}
     */
    protected function uploadedImage(Request $request): array
    {
        $file = $request->file('image');

        if (! $file instanceof UploadedFile) {
            return [];
        }

        return ['image_path' => ContentImage::store($file)];
    }

    /**
     * List rows of this version. Filters: filter[status] and the parent filter
     * (e.g. filter[division]=<uid>). Default sort: sort_order.
     */
    #[Authorize('view', 'course')]
    public function index(Request $request, Course $course): AnonymousResourceCollection
    {
        $version = $this->version($request);
        $query = $this->model()::query()->inVersion($version);
        $this->scopeList($query);

        $filters = [AllowedFilter::exact('status')];

        if ($parent = $this->parent()) {
            [$name, $table, $foreignKey] = $parent;
            $filters[] = AllowedFilter::callback($name, fn (Builder $query, mixed $value) => $query->whereIn(
                $foreignKey,
                fn ($sub) => $sub->select('id')->from($table)->where('course_version_id', $version->id)->whereIn('uid', (array) $value),
            ));
        }

        $fillable = $this->model()::query()->getModel()->getFillable();
        $sorts = match (true) {
            in_array('sort_order', $fillable, true) => ['sort_order', 'created_at'],
            in_array('number', $fillable, true) => ['number', 'created_at'],
            default => ['created_at'],
        };

        $rows = QueryBuilder::for($query)
            ->allowedFilters(...$filters)
            ->allowedSorts(...$sorts)
            ->allowedIncludes(...$this->includes())
            ->defaultSort($sorts[0], 'id');

        $page = JsonApiPagination::paginate($rows, $request, $this->pageSize());
        app(ContentPreloader::class)->prepare($page->getCollection(), $this->requestedIncludes($request));

        return $this->resource()::collection($page);
    }

    #[Authorize('view', 'course')]
    public function show(Request $request, Course $course): JsonApiResource
    {
        $row = $this->row($request);

        // Load the requested includes here (the resource would otherwise load them itself)
        // so their rows are prepared in bulk too.
        $includes = $this->requestedIncludes($request);
        $row->loadMissing($includes);
        app(ContentPreloader::class)->prepare([$row], $includes);

        return new ($this->resource())($row);
    }

    /**
     * Archive a row (published content is never deleted).
     *
     * Every shared action takes `Course $course` so that route-model binding resolves the course
     * for the #[Authorize] check.
     */
    #[Authorize('update', 'course')]
    public function archive(Request $request, Course $course): JsonApiResource
    {
        return new ($this->resource())($this->editor->archive($this->row($request)));
    }

    #[Authorize('update', 'course')]
    public function restore(Request $request, Course $course): JsonApiResource
    {
        return new ($this->resource())($this->editor->restore($this->row($request)));
    }

    /**
     * Delete a row that was never published, with everything under it.
     */
    #[Authorize('update', 'course')]
    public function destroy(Request $request, Course $course): Response
    {
        $this->editor->delete($this->row($request));

        return response()->noContent();
    }

    /**
     * Set the order of rows that share a parent: {"uids": [...]} in the new order.
     */
    #[Authorize('update', 'course')]
    public function reorder(ReorderRequest $request, Course $course): Response
    {
        $this->editor->reorder($this->version($request), $this->model(), $request->input('uids'), $this->parent()[2] ?? null);

        return response()->noContent();
    }

    /**
     * The allowed includes the request asked for.
     *
     * @return list<string>
     */
    protected function requestedIncludes(Request $request): array
    {
        return array_values(array_intersect(explode(',', (string) $request->query('include', '')), $this->includes()));
    }

    protected function created(Model $row): JsonResponse
    {
        return (new ($this->resource())($row))->response()->setStatusCode(201);
    }

    protected function version(Request $request): CourseVersion
    {
        return $request->route('version');
    }

    protected function row(Request $request): Model
    {
        return $request->route($this->parameter());
    }
}
