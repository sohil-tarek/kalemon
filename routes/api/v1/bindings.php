<?php

use App\Enums\InstitutionRole;
use App\Enums\UserType;
use App\Http\Controllers\Api\V1\Platform\CourseVersionController;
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
| Route-model bindings of the API.
|
| They live here, NOT in the route files: `php artisan optimize` caches the routes, and a cached
| app never loads the route files — bindings declared there silently disappear in production
| and every {version} / {unit} / … parameter arrives as a plain string (HTTP 500).
| This file is loaded by App\Providers\RouteBindingServiceProvider on every request.
|
| Explicit binders run in URI order, so {course} is resolved before {version} and the content uids.
*/

// {member} only ever resolves to a platform-team account.
Route::bind('member', fn (string $value): User => User::query()
    ->where('type', UserType::Platform)
    ->whereKey((int) $value)
    ->firstOrFail());

Route::bind('admin', function (string $value, Illuminate\Routing\Route $route): InstitutionMember {
    $institution = $route->parameter('institution');

    return InstitutionMember::query()
        ->where('institution_id', $institution instanceof Institution ? $institution->id : (int) $institution)
        ->where('role', InstitutionRole::SchoolAdmin)
        ->whereKey((int) $value)
        ->firstOrFail();
});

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

Route::bind('axis', function (string $value, Illuminate\Routing\Route $route): Axis {
    $course = $route->parameter('course');

    return Axis::query()
        ->where('course_id', $course instanceof Course ? $course->id : (int) $course)
        ->whereKey((int) $value)
        ->firstOrFail();
});

// Resolve {course} first (explicit binders run in URI order), so the {version} and content
// binders below receive the model instead of loading the course a second time.
Route::model('course', Course::class);

Route::bind('version', function (string $value, Illuminate\Routing\Route $route): CourseVersion {
    $course = $route->parameter('course');

    return CourseVersionController::resolve($course instanceof Course ? $course : Course::query()->findOrFail((int) $course), $value);
});

Route::bind('proposal', fn (string $value): ContentTypeProposal => ContentTypeProposal::query()->findOrFail((int) $value));

Route::bind('media', fn (string $value): MediaAsset => MediaAsset::query()->findOrFail((int) $value));

/*
| Content-tree rows, addressed by uid inside one course version.
*/
foreach ([
    'division' => Division::class,
    'unit' => Unit::class,
    'unitOutcome' => UnitOutcome::class,
    'lesson' => Lesson::class,
    'lessonOutcome' => LessonOutcome::class,
    'element' => LessonElement::class,
    'vocabularyItem' => VocabularyItem::class,
] as $parameter => $model) {
    Route::bind($parameter, function (string $value, Illuminate\Routing\Route $route) use ($model) {
        $version = $route->parameter('version');
        $versionId = $version instanceof CourseVersion ? $version->id : null;

        if ($versionId === null) {
            $course = $route->parameter('course');
            $course = $course instanceof Course ? $course : Course::query()->findOrFail((int) $course);

            // School portal content routes have a course and no {version}: read the published version.
            if ($version === null) {
                abort_if($course->published_version_id === null, 404);
                $versionId = $course->published_version_id;
            } else {
                $versionId = CourseVersionController::resolve($course, (string) $version)->id;
            }
        }

        return $model::query()->where('course_version_id', $versionId)->where('uid', $value)->firstOrFail();
    });
}

/*
| Questions and exams belong to the course in the URL.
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
