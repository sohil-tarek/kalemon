<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\Institution;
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
     * Optional `school_id`: that school's switched-on courses. The caller must belong to it.
     */
    public function courses(Request $request): JsonResponse
    {
        $courses = $this->school($request)->courses()
            ->wherePivot('is_enabled', true)
            ->get(['courses.id', 'courses.name', 'courses.published_version_id']);

        $versionIds = $courses->pluck('published_version_id')->filter()->all();
        $divisions = $versionIds === []
            ? collect()
            : Division::query()
                ->whereIn('course_version_id', $versionIds)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->get(['course_version_id', 'uid', 'code', 'name'])
                ->groupBy('course_version_id');

        return new JsonResponse(['data' => $courses->map(fn ($course): array => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => [
                'name' => $course->name,
                'divisions' => ($divisions->get($course->published_version_id) ?? collect())->map(fn (Division $division): array => [
                    'uid' => $division->uid,
                    'code' => $division->code,
                    'name' => $division->name,
                ])->values()->all(),
            ],
        ])->values()->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * The school whose courses are listed. `school_id` selects one of the caller's schools.
     */
    private function school(Request $request): Institution
    {
        $context = app(SchoolContext::class);

        if (! $request->filled('school_id')) {
            return $context->school();
        }

        $schoolId = (int) $request->validate([
            'school_id' => ['required', 'integer', 'exists:institutions,id'],
        ])['school_id'];

        if ($schoolId === $context->schoolId()) {
            return $context->school();
        }

        $member = $request->user()->institutionMemberships()
            ->where('institution_id', $schoolId)
            ->whereIn('role', match ($request->attributes->get('portal_role')) {
                PortalRole::Staff => InstitutionRole::assignableStaff(),
                default => [InstitutionRole::SchoolAdmin],
            })
            ->where('status', UserStatus::Active)
            ->whereHas('institution', fn ($query) => $query->where('status', '!=', InstitutionStatus::Suspended))
            ->with('institution')
            ->first();

        if ($member === null) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }

        return $member->institution;
    }
}
