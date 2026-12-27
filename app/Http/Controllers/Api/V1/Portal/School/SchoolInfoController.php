<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\ExamResource;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Unit;
use App\Queries\School\TeacherQuery;
use App\Services\Portal\SchoolContext;
use App\Support\ContentImage;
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
     * Optional `school_id`: that school's switched-on courses. The caller must belong to it.
     */
    public function courses(Request $request): JsonResponse
    {
        $courses = app(SchoolContext::class)->schoolFor($request)->courses()
            ->wherePivot('is_enabled', true)
            ->get(['courses.id', 'courses.name', 'courses.published_version_id']);

        $versionIds = $courses->pluck('published_version_id')->filter()->all();
        $divisions = $versionIds === []
            ? collect()
            : Division::query()
                ->whereIn('course_version_id', $versionIds)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->get(['id', 'course_version_id', 'uid', 'code', 'name', 'image_path'])
                ->groupBy('course_version_id');

        $divisionIds = $divisions->flatten()->pluck('id')->all();
        $units = $divisionIds === []
            ? collect()
            : Unit::query()
                ->whereIn('division_id', $divisionIds)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->get(['id', 'division_id', 'uid', 'code', 'title', 'image_path'])
                ->groupBy('division_id');

        $courseIds = $courses->pluck('id')->all();
        $exams = $courseIds === []
            ? collect()
            : Exam::query()
                ->whereIn('course_id', $courseIds)
                ->where('status', ContentStatus::Published)
                ->whereIn('scope', [ExamScope::Division, ExamScope::Unit])
                ->orderBy('id')
                ->get();
        $divisionExams = $exams->where('scope', ExamScope::Division)->keyBy('division_uid');
        $unitExams = $exams->where('scope', ExamScope::Unit)->keyBy('unit_uid');

        return new JsonResponse(['data' => $courses->map(fn ($course): array => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => [
                'name' => $course->name,
                'divisions' => ($divisions->get($course->published_version_id) ?? collect())->map(fn (Division $division): array => [
                    'uid' => $division->uid,
                    'code' => $division->code,
                    'name' => $division->name,
                    'image_url' => ContentImage::url($division->image_path),
                    'exam' => ExamResource::summary($divisionExams->get($division->uid)),
                    'units' => ($units->get($division->id) ?? collect())->map(fn (Unit $unit): array => [
                        'uid' => $unit->uid,
                        'code' => $unit->code,
                        'title' => $unit->title,
                        'image_url' => ContentImage::url($unit->image_path),
                        'exam' => ExamResource::summary($unitExams->get($unit->uid)),
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ])->values()->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
