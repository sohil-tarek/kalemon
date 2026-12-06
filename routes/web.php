<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'name' => config('app.name').' API',
    'version' => 'v1',
    'base_url' => url('/public/api/v1'),
    'docs' => config('kalemon.api_docs_enabled') ? url('/docs') : null,
    'health' => url('/up'),
]));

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
