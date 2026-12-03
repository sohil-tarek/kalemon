<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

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
