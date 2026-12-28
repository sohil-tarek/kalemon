<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Services\Portal\StudentLessons;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LessonController extends Controller
{
    public function __construct(private StudentLessons $lessons) {}

    public function show(Request $request, string $courseKey, string $lessonKey): JsonResponse
    {
        $learner = $this->learner($request);
        $lesson = $this->lessons->lesson($learner, $courseKey, $lessonKey);

        return new JsonResponse(['data' => [
            'type' => 'lessons',
            'id' => $lesson->uid,
            'attributes' => $this->lessons->lessonPayload($lesson, $learner),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function showByKey(Request $request, string $lessonKey): JsonResponse
    {
        $learner = $this->learner($request);
        $lesson = $this->lessons->lessonByKey($learner, $lessonKey);

        return new JsonResponse(['data' => [
            'type' => 'lessons',
            'id' => $lesson->uid,
            'attributes' => $this->lessons->lessonPayload($lesson, $learner),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function element(Request $request, string $elementKey): JsonResponse
    {
        $learner = $this->learner($request);
        $element = $this->lessons->element($learner, $elementKey);

        return new JsonResponse(['data' => [
            'type' => 'lesson_elements',
            'id' => $element->uid,
            'attributes' => $this->lessons->elementPayload($element, $learner),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
