<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentCourses;
use App\Services\Portal\StudentDashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use StudentJson;

    public function __construct(
        private StudentDashboard $dashboard,
        private StudentCourses $courses,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $learner = $this->learner($request);

        return $this->json('student_dashboard', $learner->id, $this->dashboard->dashboard($learner));
    }

    public function resume(Request $request): JsonResponse
    {
        $learner = $this->learner($request);

        return $this->json('student_resume', $learner->id, $this->dashboard->resume($learner));
    }

    public function activeCourse(Request $request): JsonResponse
    {
        $data = $request->validate(['course_id' => ['required', 'integer']]);
        $course = $this->dashboard->setActiveCourse($this->learner($request), (int) $data['course_id']);

        return $this->json('active_course', $course->id, [
            'course_id' => $course->id,
            'name' => $course->name,
            'code' => $course->code,
        ]);
    }

    public function week(Request $request): JsonResponse
    {
        $from = $request->query('from');
        $to = $request->query('to');

        return $this->json('student_week', 'week', $this->dashboard->week(
            $this->learner($request),
            is_string($from) ? $from : null,
            is_string($to) ? $to : null,
        ));
    }

    public function tree(Request $request, string $courseKey): JsonResponse
    {
        $learner = $this->learner($request);
        $course = $this->courses->course($learner, $courseKey);

        return $this->json('courses', $course->id, $this->courses->tree($learner, $course));
    }
}
