<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Http\Controllers\Controller;
use App\Queries\School\TeacherQuery;
use App\Services\Portal\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only facts about the school for the portal's forms and counters.
 */
class SchoolInfoController extends Controller
{
    /**
     * Student and teacher seats: used / limit / available. Read-only: only the Kalemon team
     * changes seats (platform API: PATCH /platform/institutions/{id}). `?type=teacher|student|staff`.
     */
    public function seats(Request $request, TeacherQuery $teachers): JsonResponse
    {
        $school = app(SchoolContext::class)->school();
        $usedStudents = $school->usedStudentSeats();
        $seats = [
            'teacher' => $teachers->seats($school),
            'student' => ['used' => $usedStudents, 'limit' => $school->student_seats, 'available' => max(0, $school->student_seats - $usedStudents)],
            'staff' => ['used' => $school->usedStaffSeats(), 'limit' => $school->staff_seats, 'available' => max(0, $school->staff_seats - $school->usedStaffSeats())],
        ];

        $type = $request->query('type');
        $attributes = is_string($type) && isset($seats[$type]) ? $seats[$type] : $seats;

        return new JsonResponse(['data' => ['type' => 'seats', 'id' => (string) $school->id, 'attributes' => $attributes]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Courses switched on for the school (for the teacher form's course picker).
     */
    public function courses(): JsonResponse
    {
        $courses = app(SchoolContext::class)->school()->courses()
            ->wherePivot('is_enabled', true)
            ->orderBy('courses.name')
            ->get(['courses.id', 'courses.name']);

        return new JsonResponse(['data' => $courses->map(fn ($course): array => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => ['name' => $course->name],
        ])->values()->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
