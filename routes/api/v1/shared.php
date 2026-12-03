<?php

use App\Http\Controllers\Api\V1\CountryController;
use App\Http\Controllers\Api\V1\EnumController;
use Illuminate\Support\Facades\Route;

/*
| Lookups any logged-in user may read.
*/
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('enums', EnumController::class)->name('enums');
    Route::get('countries', CountryController::class)->name('countries');
});
