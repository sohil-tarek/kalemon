<?php

use App\Http\Middleware\SetLocaleFromHeader;
use Illuminate\Support\Facades\Route;

/*
| Kalemon API. Everything lives under /api/v1 (docs/api-conventions.md §1).
*/
Route::prefix('v1')
    ->name('v1.')
    ->middleware([SetLocaleFromHeader::class, 'throttle:api'])
    ->group(function (): void {
        require __DIR__.'/api/v1/auth.php';
        require __DIR__.'/api/v1/shared.php';

        Route::prefix('platform')
            ->name('platform.')
            ->middleware(['auth:sanctum', 'abilities:platform', 'active'])
            ->group(__DIR__.'/api/v1/platform.php');

        Route::prefix('portal')
            ->name('portal.')
            ->group(__DIR__.'/api/v1/portal.php');
    });
