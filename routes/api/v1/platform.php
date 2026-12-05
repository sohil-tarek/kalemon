<?php

use App\Enums\InstitutionRole;
use App\Enums\UserType;
use App\Http\Controllers\Api\V1\Platform\AuditLogController;
use App\Http\Controllers\Api\V1\Platform\AxisController;
use App\Http\Controllers\Api\V1\Platform\Content\DivisionController;
use App\Http\Controllers\Api\V1\Platform\Content\LessonController;
use App\Http\Controllers\Api\V1\Platform\Content\LessonElementController;
use App\Http\Controllers\Api\V1\Platform\Content\LessonOutcomeController;
use App\Http\Controllers\Api\V1\Platform\Content\UnitController;
use App\Http\Controllers\Api\V1\Platform\Content\UnitOutcomeController;
use App\Http\Controllers\Api\V1\Platform\Content\VocabularyItemController;
use App\Http\Controllers\Api\V1\Platform\ContentTypeController;
use App\Http\Controllers\Api\V1\Platform\ContentTypeProposalController;
use App\Http\Controllers\Api\V1\Platform\CourseController;
use App\Http\Controllers\Api\V1\Platform\CourseVersionController;
use App\Http\Controllers\Api\V1\Platform\DashboardController;
use App\Http\Controllers\Api\V1\Platform\ExamController;
use App\Http\Controllers\Api\V1\Platform\ImportController;
use App\Http\Controllers\Api\V1\Platform\InstitutionAdminController;
use App\Http\Controllers\Api\V1\Platform\InstitutionController;
use App\Http\Controllers\Api\V1\Platform\InstitutionCourseController;
use App\Http\Controllers\Api\V1\Platform\LearnerController;
use App\Http\Controllers\Api\V1\Platform\LearnerEnrollmentController;
use App\Http\Controllers\Api\V1\Platform\MediaController;
use App\Http\Controllers\Api\V1\Platform\QuestionController;
use App\Http\Controllers\Api\V1\Platform\SchoolRequestController;
use App\Http\Controllers\Api\V1\Platform\SupportTicketController;
use App\Http\Controllers\Api\V1\Platform\TeamController;
use App\Models\Axis;
use App\Models\ContentTypeProposal;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use App\Models\VocabularyItem;
use Illuminate\Support\Facades\Route;

/*
| /api/v1/platform — the platform-admin API (Bearer token with the `platform` ability).
*/

// {member} only ever resolves to a platform-team account.
Route::bind('member', fn (string $value): User => User::query()
    ->where('type', UserType::Platform)
    ->whereKey((int) $value)
    ->firstOrFail());

Route::prefix('team')->name('team.')->controller(TeamController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{member}', 'show')->name('show');
    Route::patch('{member}', 'update')->name('update');
    Route::post('{member}/suspend', 'suspend')->name('suspend');
    Route::post('{member}/activate', 'activate')->name('activate');
    Route::post('{member}/resend-invitation', 'resendInvitation')->name('resend-invitation');
});

/*
| Institutions (المؤسسات).
*/
Route::bind('admin', function (string $value, Illuminate\Routing\Route $route): InstitutionMember {
    $institution = $route->parameter('institution');

    return InstitutionMember::query()
        ->where('institution_id', $institution instanceof Institution ? $institution->id : (int) $institution)
        ->where('role', InstitutionRole::SchoolAdmin)
        ->whereKey((int) $value)
        ->firstOrFail();
});

Route::prefix('institutions')->name('institutions.')->group(function (): void {
    Route::controller(InstitutionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('validate', 'validateStep')->name('validate');
        Route::get('{institution}', 'show')->name('show');
        Route::patch('{institution}', 'update')->name('update');
        Route::post('{institution}/suspend', 'suspend')->name('suspend');
        Route::post('{institution}/activate', 'activate')->name('activate');
    });

    Route::controller(InstitutionCourseController::class)->group(function (): void {
        Route::get('{institution}/courses', 'index')->name('courses.index');
        Route::post('{institution}/courses/{course}/enable', 'enable')->name('courses.enable');
        Route::post('{institution}/courses/{course}/disable', 'disable')->name('courses.disable');
    });

    Route::controller(InstitutionAdminController::class)->group(function (): void {
        Route::get('{institution}/admins', 'index')->name('admins.index');
        Route::post('{institution}/admins', 'store')->name('admins.store');
        Route::post('{institution}/admins/{admin}/resend-invitation', 'resendInvitation')->name('admins.resend-invitation');
    });
});

/*
| Independent learners (المتعلمون المستقلون). School students are never reachable here (404).
*/
Route::bind('learner', fn (string $value): Learner => Learner::query()
    ->whereNull('institution_id')
    ->whereKey((int) $value)
    ->firstOrFail());

Route::bind('enrollment', function (string $value, Illuminate\Routing\Route $route): Enrollment {
    $learner = $route->parameter('learner');

    return Enrollment::query()
        ->where('learner_id', $learner instanceof Learner ? $learner->id : (int) $learner)
        ->whereKey((int) $value)
        ->firstOrFail();
});

Route::prefix('learners')->name('learners.')->group(function (): void {
    Route::controller(LearnerController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{learner}', 'show')->name('show');
        Route::patch('{learner}', 'update')->name('update');
        Route::post('{learner}/suspend', 'suspend')->name('suspend');
        Route::post('{learner}/activate', 'activate')->name('activate');
        Route::post('{learner}/resend-invitation', 'resendInvitation')->name('resend-invitation');
        Route::get('{learner}/export', 'export')->name('export');
    });

    Route::controller(LearnerEnrollmentController::class)->group(function (): void {
        Route::get('{learner}/enrollments', 'index')->name('enrollments.index');
        Route::post('{learner}/enrollments', 'store')->name('enrollments.store');
        Route::post('{learner}/enrollments/{enrollment}/archive', 'archive')->name('enrollments.archive');
    });
});

/*
| Courses (الكورسات), their axes and versions.
*/
Route::bind('axis', function (string $value, Illuminate\Routing\Route $route): Axis {
    $course = $route->parameter('course');

    return Axis::query()
        ->where('course_id', $course instanceof Course ? $course->id : (int) $course)
        ->whereKey((int) $value)
        ->firstOrFail();
});

Route::bind('version', function (string $value, Illuminate\Routing\Route $route): CourseVersion {
    $course = $route->parameter('course');

    return CourseVersionController::resolve($course instanceof Course ? $course : Course::query()->findOrFail((int) $course), $value);
});

Route::prefix('courses')->name('courses.')->group(function (): void {
    Route::controller(CourseController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('validate', 'validateStep')->name('validate');
        Route::get('{course}', 'show')->name('show');
        Route::patch('{course}', 'update')->name('update');
        Route::patch('{course}/visibility', 'visibility')->name('visibility');
    });

    Route::controller(AxisController::class)->group(function (): void {
        Route::get('{course}/axes', 'index')->name('axes.index');
        Route::post('{course}/axes', 'store')->name('axes.store');
        Route::patch('{course}/axes/{axis}', 'update')->name('axes.update');
        Route::delete('{course}/axes/{axis}', 'destroy')->name('axes.destroy');
        Route::post('{course}/axes/{axis}/archive', 'archive')->name('axes.archive');
        Route::post('{course}/axes/{axis}/restore', 'restore')->name('axes.restore');
    });

    Route::controller(CourseVersionController::class)->group(function (): void {
        Route::get('{course}/versions', 'index')->name('versions.index');
        Route::post('{course}/versions', 'store')->name('versions.store');
        Route::get('{course}/versions/compare', 'compare')->name('versions.compare');
        Route::get('{course}/versions/{version}', 'show')->name('versions.show');
        Route::delete('{course}/versions/{version}', 'destroy')->name('versions.destroy');
        Route::get('{course}/versions/{version}/publish-checks', 'publishChecks')->name('versions.publish-checks');
        Route::post('{course}/versions/{version}/publish', 'publish')->name('versions.publish');
    });
});

/*
| Content tree of one course version: divisions, units, outcomes, lessons, elements, vocabulary.
| Items are addressed by their stable uid. Only the draft version accepts changes.
*/
$contentTypes = [
    // segment => [controller, route parameter, model, reorderable]
    'divisions' => [DivisionController::class, 'division', Division::class, true],
    'units' => [UnitController::class, 'unit', Unit::class, true],
    'unit-outcomes' => [UnitOutcomeController::class, 'unitOutcome', UnitOutcome::class, false],
    'lessons' => [LessonController::class, 'lesson', Lesson::class, true],
    'lesson-outcomes' => [LessonOutcomeController::class, 'lessonOutcome', LessonOutcome::class, false],
    'elements' => [LessonElementController::class, 'element', LessonElement::class, true],
    'vocabulary' => [VocabularyItemController::class, 'vocabularyItem', VocabularyItem::class, false],
];

foreach ($contentTypes as [, $parameter, $model]) {
    Route::bind($parameter, function (string $value, Illuminate\Routing\Route $route) use ($model) {
        $version = $route->parameter('version');
        $versionId = $version instanceof CourseVersion ? $version->id : null;

        if ($versionId === null) {
            $course = $route->parameter('course');
            $versionId = CourseVersionController::resolve($course instanceof Course ? $course : Course::query()->findOrFail((int) $course), (string) $version)->id;
        }

        return $model::query()->where('course_version_id', $versionId)->where('uid', $value)->firstOrFail();
    });
}

Route::prefix('courses/{course}/versions/{version}')->name('content.')->group(function () use ($contentTypes): void {
    foreach ($contentTypes as $segment => [$controller, $parameter, , $reorderable]) {
        Route::controller($controller)->prefix($segment)->name($segment.'.')->group(function () use ($parameter, $reorderable): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');

            if ($reorderable) {
                Route::post('reorder', 'reorder')->name('reorder');
            }

            Route::get("{{$parameter}}", 'show')->name('show');
            Route::patch("{{$parameter}}", 'update')->name('update');
            Route::delete("{{$parameter}}", 'destroy')->name('destroy');
            Route::post("{{$parameter}}/archive", 'archive')->name('archive');
            Route::post("{{$parameter}}/restore", 'restore')->name('restore');
        });
    }

    Route::get('lessons/{lesson}/publish-checks', [LessonController::class, 'publishChecks'])->name('lessons.publish-checks');
});

/*
| Content types (أنواع المحتوى) and proposals for new ones.
*/
Route::bind('proposal', fn (string $value): ContentTypeProposal => ContentTypeProposal::query()->findOrFail((int) $value));

Route::prefix('content-types')->name('content-types.')->controller(ContentTypeController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{contentType}', 'show')->name('show');
    Route::patch('{contentType}', 'update')->name('update');
    Route::delete('{contentType}', 'destroy')->name('destroy');
    Route::post('{contentType}/archive', 'archive')->name('archive');
    Route::post('{contentType}/restore', 'restore')->name('restore');
});

Route::prefix('content-type-proposals')->name('content-type-proposals.')->controller(ContentTypeProposalController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{proposal}', 'show')->name('show');
    Route::post('{proposal}/approve', 'approve')->name('approve');
    Route::post('{proposal}/reject', 'reject')->name('reject');
});

/*
| Media library (مكتبة الوسائط).
*/
Route::bind('media', fn (string $value): MediaAsset => MediaAsset::query()->findOrFail((int) $value));

Route::prefix('media')->name('media.')->controller(MediaController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::post('videos', 'linkVideo')->name('videos.store');
    Route::get('{media}', 'show')->name('show');
    Route::delete('{media}', 'destroy')->name('destroy');
});

/*
| Question bank and exams of a course.
*/
foreach (['question' => Question::class, 'exam' => Exam::class] as $parameter => $model) {
    Route::bind($parameter, function (string $value, Illuminate\Routing\Route $route) use ($model) {
        $course = $route->parameter('course');

        return $model::query()
            ->where('course_id', $course instanceof Course ? $course->id : (int) $course)
            ->whereKey((int) $value)
            ->firstOrFail();
    });
}

Route::prefix('courses/{course}/questions')->name('questions.')->controller(QuestionController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{question}', 'show')->name('show');
    Route::patch('{question}', 'update')->name('update');
    Route::delete('{question}', 'destroy')->name('destroy');
    Route::post('{question}/publish', 'publish')->name('publish');
    Route::post('{question}/archive', 'archive')->name('archive');
    Route::post('{question}/restore', 'restore')->name('restore');
});

Route::prefix('courses/{course}/exams')->name('exams.')->controller(ExamController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{exam}', 'show')->name('show');
    Route::patch('{exam}', 'update')->name('update');
    Route::delete('{exam}', 'destroy')->name('destroy');
    Route::post('{exam}/duplicate', 'duplicate')->name('duplicate');
    Route::get('{exam}/readiness', 'readiness')->name('readiness');
    Route::post('{exam}/publish', 'publish')->name('publish');
    Route::post('{exam}/archive', 'archive')->name('archive');
});

/*
| Excel course import.
*/
Route::prefix('imports')->name('imports.')->controller(ImportController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('template', 'template')->name('template');
    Route::post('/', 'store')->name('store');
    Route::get('{import}', 'show')->whereNumber('import')->name('show');
    Route::delete('{import}', 'destroy')->whereNumber('import')->name('destroy');
    Route::post('{import}/check', 'check')->whereNumber('import')->name('check');
    Route::post('{import}/apply', 'apply')->whereNumber('import')->name('apply');
});

/*
| School requests and support tickets.
*/
Route::prefix('school-requests')->name('school-requests.')->controller(SchoolRequestController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('{schoolRequest}', 'show')->whereNumber('schoolRequest')->name('show');
    Route::post('{schoolRequest}/complete', 'complete')->whereNumber('schoolRequest')->name('complete');
    Route::post('{schoolRequest}/reject', 'reject')->whereNumber('schoolRequest')->name('reject');
});

Route::prefix('tickets')->name('tickets.')->controller(SupportTicketController::class)->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('{ticket}', 'show')->whereNumber('ticket')->name('show');
    Route::patch('{ticket}', 'update')->whereNumber('ticket')->name('update');
    Route::post('{ticket}/close', 'close')->whereNumber('ticket')->name('close');
    Route::get('{ticket}/learner', 'learner')->whereNumber('ticket')->name('learner');
});

/*
| Dashboard and audit log.
*/
Route::get('dashboard', DashboardController::class)->name('dashboard');
Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
Route::get('audit-logs/export', [AuditLogController::class, 'export'])->name('audit-logs.export');
