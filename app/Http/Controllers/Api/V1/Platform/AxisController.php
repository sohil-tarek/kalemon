<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Courses\ManageAxes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Courses\StoreAxisRequest;
use App\Http\Requests\Platform\Courses\UpdateAxisRequest;
use App\Http\Resources\AxisResource;
use App\Models\Axis;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Course axes (محاور الكورس). Each axis becomes one row in the student report.
 */
class AxisController extends Controller
{
    #[Authorize('view', 'course')]
    public function index(Course $course): AnonymousResourceCollection
    {
        return AxisResource::collection($course->axes()->withCount('unitOutcomes')->get());
    }

    #[Authorize('manageAxes', 'course')]
    public function store(StoreAxisRequest $request, Course $course, ManageAxes $axes): JsonResponse
    {
        return (new AxisResource($axes->create($course, $request->validated())))->response()->setStatusCode(201);
    }

    #[Authorize('manageAxes', 'course')]
    public function update(UpdateAxisRequest $request, Course $course, Axis $axis, ManageAxes $axes): AxisResource
    {
        return new AxisResource($axes->update($axis, $request->validated()));
    }

    #[Authorize('manageAxes', 'course')]
    public function archive(Course $course, Axis $axis, ManageAxes $axes): AxisResource
    {
        return new AxisResource($axes->archive($axis));
    }

    #[Authorize('manageAxes', 'course')]
    public function restore(Course $course, Axis $axis, ManageAxes $axes): AxisResource
    {
        return new AxisResource($axes->restore($axis));
    }

    /**
     * Delete an axis that nothing uses yet. Otherwise archive it (AXIS_IN_USE).
     */
    #[Authorize('manageAxes', 'course')]
    public function destroy(Course $course, Axis $axis, ManageAxes $axes): Response
    {
        $axes->delete($axis);

        return response()->noContent();
    }
}
