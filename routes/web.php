<?php

use App\Http\Controllers\BareqLessonPreviewController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
| What this API is and where its docs are (was at "/" before the platform frontend moved there).
*/
$apiInfo = fn () => response()->json([
    'name' => config('app.name').' API',
    'version' => 'v1',
    'base_url' => url('/api/v1'),
    'docs' => config('kalemon.api_docs_enabled') ? url('/docs') : null,
    'school_docs' => config('kalemon.api_docs_enabled') ? url('/docs/school') : null,
    'health' => url('/up'),
]);

Route::get('/api', $apiInfo)->name('api.info');

/*
| API documentation (Swagger UI). Sources of truth: docs/openapi.yaml (admin) and
| docs/openapi-school.yaml (school portal).
| Disabled in production unless API_DOCS_ENABLED=true.
*/
if (config('kalemon.api_docs_enabled')) {
    // Admin dashboard (Kalemon team).
    Route::view('/docs', 'api-docs', ['specRoute' => 'api-docs.spec', 'title' => 'Admin'])->name('api-docs');
    Route::get('/docs/openapi.yaml', fn () => response(File::get(base_path('docs/openapi.yaml')), 200, [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]))->name('api-docs.spec');

    // School portal (schools, teachers, guardians, students): docs/openapi-school.yaml.
    Route::view('/docs/school', 'api-docs', ['specRoute' => 'api-docs.school.spec', 'title' => 'School portal'])->name('api-docs.school');
    // One closure per route: `php artisan optimize` caches routes, and a closure built by another
    // closure loses its argument in the cache (500 on the live server).
    Route::get('/docs/school/openapi.yaml', fn () => response(File::get(base_path('docs/openapi-school.yaml')), 200, [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]))->name('api-docs.school.spec');

    // Teacher portal: docs/openapi-teacher.yaml.
    Route::view('/docs/school/teacher', 'api-docs', ['specRoute' => 'api-docs.teacher.spec', 'title' => 'Teacher portal'])->name('api-docs.teacher');
    Route::get('/docs/school/teacher/openapi.yaml', fn () => response(File::get(base_path('docs/openapi-teacher.yaml')), 200, [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]))->name('api-docs.teacher.spec');

    // Student portal: docs/openapi-student.yaml.
    Route::view('/docs/school/student', 'api-docs', ['specRoute' => 'api-docs.student.spec', 'title' => 'Student portal'])->name('api-docs.student');
    Route::get('/docs/school/student/openapi.yaml', fn () => response(File::get(base_path('docs/openapi-student.yaml')), 200, [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]))->name('api-docs.student.spec');
}

/*
| The school portal frontend (React build copied into public/school/, built with base "/school/").
| /school and every path under it answer with public/school/index.html. 404 until it is uploaded.
*/
Route::get('/school/{path?}', function () {
    $index = config('kalemon.school_frontend_index') ?? public_path('school/index.html');

    abort_unless(File::exists($index), 404);

    return response(File::get($index), 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]);
})
    ->where('path', '.*')
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('school-frontend');

/*
| Same-origin copy of one Bareq review activity. The lesson editor iframes this because
| bareq-l1.bareq.me sends X-Frame-Options: SAMEORIGIN and cannot be framed here.
*/
Route::get('/lesson-preview/{activity}', BareqLessonPreviewController::class)
    ->where('activity', 'E0[1-9]|E1[0-6]')
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('lesson-preview');

/*
| The platform frontend (React build copied into public/: index.html + assets/ + images).
| "/" and every frontend path (e.g. /tests?course=3, opened directly or refreshed) answer with
| public/index.html; the app's own router takes it from there. Real files in public/ (assets,
| images) are served by the web server before Laravel. /api, /docs, /school, /up and /storage are not
| frontend paths. Without a build, "/" falls back to the API info.
*/
Route::get('/{path?}', function () use ($apiInfo) {
    $index = config('kalemon.frontend_index') ?? public_path('index.html');

    if (! File::exists($index)) {
        return request()->path() === '/' ? $apiInfo() : abort(404);
    }

    return response(File::get($index), 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]);
})
    ->where('path', '^(?!api(/|$)|docs(/|$)|school(/|$)|lesson-preview(/|$)|up$|storage(/|$)).*$')
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('frontend');
