<?php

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
    'health' => url('/up'),
]);

Route::get('/api', $apiInfo)->name('api.info');

/*
| API documentation (Swagger UI). Source of truth: docs/openapi.yaml.
| Disabled in production unless API_DOCS_ENABLED=true.
*/
if (config('kalemon.api_docs_enabled')) {
    Route::view('/docs', 'api-docs')->name('api-docs');

    Route::get('/docs/openapi.yaml', fn () => response(File::get(base_path('docs/openapi.yaml')), 200, [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
    ]))->name('api-docs.spec');
}

/*
| The platform frontend (React build copied into public/: index.html + assets/ + images).
| "/" and every frontend path (e.g. /tests?course=3, opened directly or refreshed) answer with
| public/index.html; the app's own router takes it from there. Real files in public/ (assets,
| images) are served by the web server before Laravel. /api, /docs, /up and /storage are not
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
    ->where('path', '^(?!api(/|$)|docs(/|$)|up$|storage(/|$)).*$')
    ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('frontend');
