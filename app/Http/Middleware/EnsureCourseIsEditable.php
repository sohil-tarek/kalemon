<?php

namespace App\Http\Middleware;

use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An archived course is read-only: any change to it or inside it (content, versions, axes,
 * questions, exams) answers 409 COURSE_ARCHIVED. Reading, restoring and deleting stay possible.
 */
class EnsureCourseIsEditable
{
    private const ALWAYS_ALLOWED = ['v1.platform.courses.restore', 'v1.platform.courses.destroy'];

    public function handle(Request $request, Closure $next): Response
    {
        $course = $request->route('course');

        if (! $request->isMethodSafe()
            && $course instanceof Course
            && $course->isArchived()
            && ! in_array($request->route()?->getName(), self::ALWAYS_ALLOWED, true)) {
            throw BusinessRuleException::make('COURSE_ARCHIVED');
        }

        return $next($request);
    }
}
