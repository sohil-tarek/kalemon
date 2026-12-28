<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Learner;
use App\Services\Portal\StudentCourses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    public function __construct(private StudentCourses $courses) {}

    public function index(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $rows = $this->courses->courses($learner)
            ->map(fn (Course $course): array => [
                'type' => 'courses',
                'id' => (string) $course->id,
                'attributes' => $this->courses->card($learner, $course),
            ])
            ->values()
            ->all();

        return new JsonResponse(['data' => $rows], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(Request $request, string $courseKey): JsonResponse
    {
        $learner = $this->learner($request);
        $course = $this->courses->course($learner, $courseKey);

        return new JsonResponse(['data' => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => $this->courses->tree($learner, $course),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function divisions(Request $request, string $courseKey): JsonResponse
    {
        $learner = $this->learner($request);
        $course = $this->courses->course($learner, $courseKey);
        $rows = array_map(fn (array $division): array => [
            'type' => 'divisions',
            'id' => $division['uid'],
            'attributes' => $division,
        ], $this->courses->divisions($learner, $course));

        return new JsonResponse([
            'data' => $rows,
            'meta' => ['course' => ['id' => $course->id, 'code' => $course->code, 'name' => $course->name]],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function division(Request $request, string $divisionUid): JsonResponse
    {
        ['course' => $course, 'division' => $division] = $this->courses->division($this->learner($request), $divisionUid);

        return new JsonResponse([
            'data' => ['type' => 'divisions', 'id' => $division['uid'], 'attributes' => $division],
            'meta' => ['course' => ['id' => $course->id, 'code' => $course->code, 'name' => $course->name]],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function unit(Request $request, string $unitUid): JsonResponse
    {
        ['course' => $course, 'unit' => $unit] = $this->courses->unit($this->learner($request), $unitUid);

        return new JsonResponse([
            'data' => ['type' => 'units', 'id' => $unit['uid'], 'attributes' => $unit],
            'meta' => ['course' => ['id' => $course->id, 'code' => $course->code, 'name' => $course->name]],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
