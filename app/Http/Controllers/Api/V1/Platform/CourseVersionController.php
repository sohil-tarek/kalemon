<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Courses\VersionActionRequest;
use App\Http\Resources\CourseVersionResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Queries\CompareVersionsQuery;
use App\Services\Content\ContentPreloader;
use App\Services\CourseVersionService;
use App\Services\VersionPublishChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Course versions (النسخ): draft → publish → archived. `{version}` may be an id or the
 * keywords `draft` / `published`.
 */
class CourseVersionController extends Controller
{
    #[Authorize('view', 'course')]
    public function index(Course $course): AnonymousResourceCollection
    {
        $versions = $course->versions()->latest('id')->withCount(['divisions', 'units', 'lessons'])->get()
            ->each(fn (CourseVersion $version) => $version->setRelation('course', $course));

        return CourseVersionResource::collection($versions);
    }

    /**
     * Includes the version's divisions; add ?include=divisions.
     */
    #[Authorize('view', 'course')]
    public function show(Request $request, Course $course, CourseVersion $version): CourseVersionResource
    {
        // One query for the three counts, and the included divisions with their unit counts.
        $version->setRelation('course', $course)->loadCount(['divisions', 'units', 'lessons']);

        if (in_array('divisions', explode(',', (string) $request->query('include', '')), true)) {
            $version->load(['divisions' => fn ($query) => $query->withCount('units')]);
            app(ContentPreloader::class)->prepare($version->divisions);
        }

        return new CourseVersionResource($version);
    }

    /**
     * Start a new draft by copying the published version (e.g. 1.0 → 1.1).
     */
    #[Authorize('manageVersions', 'course')]
    public function store(VersionActionRequest $request, Course $course, CourseVersionService $versions): JsonResponse
    {
        $draft = $versions->startDraft($course, $request->input('change_summary'));

        return (new CourseVersionResource($draft->setRelation('course', $course)))->response()->setStatusCode(201);
    }

    /**
     * Dry run of the publish checks: {blocking: [...], warnings: [...]}.
     */
    #[Authorize('view', 'course')]
    public function publishChecks(Course $course, CourseVersion $version, VersionPublishChecker $checker): JsonResponse
    {
        return new JsonResponse(['meta' => $checker->check($version)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Publish the draft. The previous published version is archived. Owner only.
     */
    #[Authorize('publish', 'course')]
    public function publish(VersionActionRequest $request, Course $course, CourseVersion $version, CourseVersionService $versions): CourseVersionResource
    {
        return new CourseVersionResource($versions->publish($version, $request->input('change_summary'))->loadMissing('course'));
    }

    /**
     * Discard a draft (only when a published version exists to fall back to).
     */
    #[Authorize('manageVersions', 'course')]
    public function destroy(Course $course, CourseVersion $version, CourseVersionService $versions): Response
    {
        $versions->discard($version);

        return response()->noContent();
    }

    /**
     * Compare two versions: ?from=published&to=draft (ids or keywords).
     */
    #[Authorize('view', 'course')]
    public function compare(Request $request, Course $course, CompareVersionsQuery $compare): JsonResponse
    {
        $from = self::resolve($course, (string) $request->query('from', 'published'));
        $to = self::resolve($course, (string) $request->query('to', 'draft'));

        return new JsonResponse(['meta' => [
            'from' => $from->version_number,
            'to' => $to->version_number,
            'changes' => $compare->handle($from, $to),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * An id, `draft` or `published`, always scoped to the course.
     */
    public static function resolve(Course $course, string $value): CourseVersion
    {
        $id = match ($value) {
            'draft' => $course->draft_version_id,
            'published' => $course->published_version_id,
            default => ctype_digit($value) ? (int) $value : null,
        };

        // "draft" / "published" are aliases: say clearly when the course has no such version right now.
        if ($id === null && $value === 'draft') {
            throw BusinessRuleException::make('NO_DRAFT_VERSION', 404);
        }

        if ($id === null && $value === 'published') {
            throw BusinessRuleException::make('NO_PUBLISHED_VERSION', 404);
        }

        return $course->versions()->whereKey($id)->firstOrFail()->setRelation('course', $course);
    }
}
